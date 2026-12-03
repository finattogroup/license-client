<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Models\AccessRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Grava as respostas do financeiro e aplica a trava: com mais de 3 donos perdendo acesso no mesmo dia,
 * as perdas novas ficam retidas até alguém chamar applyHeld().
 *
 * @phpstan-import-type Answer from AccessRecord
 */
final class AccessStore
{
    private const DAILY_LOSS_LIMIT = 3;

    /** Tentativas das transações que travam todas as linhas: dois connect ao mesmo tempo podem dar deadlock. */
    private const ATTEMPTS = 3;

    /** Tudo, menos a chave: assim uma chave que não abre não atrapalha. */
    private const COLUMNS = ['id', 'owner_id', 'mode', 'answer', 'answered_at', 'held', 'lost_at', 'last_error', 'checked_at', 'revision', 'created_at', 'updated_at'];

    /**
     * Grava a chave e a resposta do connect. Ambiente novo entra sem contar como perda.
     *
     * @param  Answer  $answer
     */
    public function connect(string $ownerId, #[SensitiveParameter] string $key, array $answer): AccessRecord
    {
        return DB::transaction(function () use ($ownerId, $key, $answer): AccessRecord {
            $rows = $this->lockAll();
            $row = $rows->first(fn (AccessRecord $row): bool => $row->owner_id === $ownerId);

            if ($row === null) {
                $now = now();
                $row = new AccessRecord;
                $row->forceFill(['owner_id' => $ownerId, 'key' => $key, 'mode' => AccessMode::Observe->value, 'answer' => $answer, 'answered_at' => $now, 'checked_at' => $now, 'revision' => 1])->save();

                return $row;
            }

            $row->forceFill(['key' => $key, 'revision' => $row->revision + 1])->save();
            $this->apply($rows, [[$row, $answer]]);

            return $row;
        }, self::ATTEMPTS);
    }

    /**
     * @param  list<array{AccessRecord, Answer}>  $items  A linha como estava quando a consulta começou, e a resposta.
     * @return list<string> Donos cuja perda ficou retida agora.
     */
    public function save(array $items): array
    {
        if ($items === []) {
            return [];
        }

        return DB::transaction(fn (): array => $this->apply($this->lockAll(), $items), self::ATTEMPTS);
    }

    /**
     * Aplica a perda retida deste ambiente. Sem nada retido, não faz nada.
     * Se a retida não é mais a que a pessoa viu (`$seen`), lança AccessException e nada muda.
     *
     * @param  array<array-key, mixed>  $seen
     */
    public function applyHeld(string $ownerId, array $seen): void
    {
        $stale = DB::transaction(function () use ($ownerId, $seen): bool {
            $row = AccessRecord::query()->where('owner_id', $ownerId)->lockForUpdate()->first();

            if ($row === null || $row->held === null) {
                return false;
            }

            $held = AccessRecord::cleanAnswer($row->held);

            if ($held !== null && self::sorted($held) !== self::sorted(AccessRecord::cleanAnswer($seen))) {
                return true;
            }

            $row->forceFill(['held' => null, 'revision' => $row->revision + 1]);

            if ($held !== null) {
                $row->forceFill(['answer' => $held, 'lost_at' => now()]);
            }

            $row->save();

            return false;
        });

        // Fora da transação: não houve gravação para desfazer.
        if ($stale) {
            throw new AccessException('A perda retida mudou desde que você a viu. Confira de novo e tente outra vez.');
        }
    }

    /**
     * Perda: `active` de true para false, ou um módulo que passava e deixa de passar.
     * Sem resposta antes, tudo passava.
     *
     * @param  Answer|null  $old
     * @param  Answer  $new
     */
    public static function loses(?array $old, array $new): bool
    {
        $names = array_merge([null], array_keys($old['modules'] ?? []), array_keys($new['modules']));

        foreach ($names as $name) {
            if (AccessRecord::can($old, $name) && ! AccessRecord::can($new, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, AccessRecord>
     */
    private function lockAll(): Collection
    {
        return AccessRecord::query()->select(self::COLUMNS)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Grava as respostas com a trava, dentro da transação, com as linhas já travadas.
     * Descarta a resposta se a linha mudou desde que a consulta começou (`revision`).
     *
     * @param  Collection<int, AccessRecord>  $rows
     * @param  list<array{AccessRecord, Answer}>  $items
     * @return list<string> Donos cuja perda ficou retida agora.
     */
    private function apply(Collection $rows, array $items): array
    {
        $losses = [];

        foreach ($items as [$seen, $answer]) {
            $row = $rows->get($seen->id);

            if ($row === null || $row->revision !== $seen->revision) {
                continue;
            }

            if (self::loses($row->validAnswer(), $answer)) {
                $losses[] = [$row, $answer];
            } else {
                $this->store($row, ['answer' => $answer, 'held' => null]);
            }
        }

        // Quem já perdeu hoje, quem já está retido e quem perde agora.
        $crowd = $rows
            ->filter(fn (AccessRecord $row): bool => $row->held !== null || $row->lost_at?->isToday() === true)
            ->keys()
            ->concat(array_map(fn (array $loss): int => $loss[0]->id, $losses))
            ->unique()
            ->count();
        $newlyHeld = [];

        foreach ($losses as [$row, $answer]) {
            $wasHeld = $row->held !== null;

            if (! $wasHeld && $crowd <= self::DAILY_LOSS_LIMIT) {
                $this->store($row, ['answer' => $answer, 'held' => null, 'lost_at' => now()]);

                continue;
            }

            // Retida: o ambiente guarda o que já tinha, mais o que voltou. Assim, o que volta nunca fica retido.
            $this->store($row, ['answer' => self::union($row->validAnswer(), $answer), 'held' => $answer]);
            $wasHeld || $newlyHeld[] = $row->owner_id;
        }

        return $newlyHeld;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function store(AccessRecord $row, array $changes): void
    {
        $now = now();

        $row->forceFill($changes + ['answered_at' => $now, 'checked_at' => $now, 'last_error' => null, 'revision' => $row->revision + 1])->save();
    }

    /**
     * A resposta com os módulos em ordem fixa, para comparar.
     *
     * @param  Answer|null  $answer
     * @return Answer|null
     */
    private static function sorted(?array $answer): ?array
    {
        if ($answer !== null) {
            ksort($answer['modules']);
        }

        return $answer;
    }

    /**
     * O que passava antes ou passa agora, só para os módulos da resposta nova (os outros passam por não
     * constarem). Sem resposta antes, continua sem resposta.
     *
     * @param  Answer|null  $old
     * @param  Answer  $new
     * @return Answer|null
     */
    private static function union(?array $old, array $new): ?array
    {
        if ($old === null) {
            return null;
        }

        $modules = [];

        foreach (array_keys($new['modules']) as $name) {
            $modules[$name] = AccessRecord::can($old, $name) || AccessRecord::can($new, $name);
        }

        // Sem nenhum módulo ligado, a resposta seria inválida e liberaria tudo: mantém também os antigos.
        if (! in_array(true, $modules, true)) {
            $modules += $old['modules'];
        }

        return ['active' => $old['active'] || $new['active'], 'modules' => $modules];
    }
}
