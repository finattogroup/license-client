<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Uma execução de `access:sync`: consulta cada ambiente, grava e avisa no log (prefixo `finatto-access`).
 * Um erro em um ambiente não para os outros.
 *
 * @phpstan-import-type Answer from AccessRecord
 */
final class AccessSync
{
    /**
     * @param  class-string<Model>|null  $owner
     */
    public function __construct(
        private readonly ?string $owner,
        private readonly FinanceiroClient $client,
        private readonly AccessStore $store,
    ) {}

    /**
     * Respostas sem perda entram na hora; as com perda entram juntas no fim, para a trava ver o conjunto.
     */
    public function run(): void
    {
        if (! AccessRecord::query()->where('checked_at', '>=', today())->exists()) {
            $this->remind();
        }

        $released = $this->release() !== null;
        $errors = [];
        $losses = [];

        foreach (AccessRecord::query()->orderBy('id')->get() as $record) {
            try {
                $answer = $this->consult($record, $released);

                if (AccessStore::loses($record->validAnswer(), $answer)) {
                    $losses[] = [$record, $answer];
                } else {
                    $this->store->save([[$record, $answer]]);
                }
            } catch (Throwable $e) {
                $error = $e instanceof AccessException ? $e->getMessage() : 'Erro inesperado ao consultar o financeiro.';

                if ($this->noteError($record, $error) && $error !== $record->last_error) {
                    $errors[$record->owner_id] = $error;
                }
            }
        }

        $newlyHeld = [];

        try {
            $newlyHeld = $this->store->save($losses);
        } catch (Throwable) {
            $errors['gravação'] = 'Erro inesperado ao gravar as respostas.';
        }

        if ($errors !== []) {
            $this->log('error', 'finatto-access: falha ao consultar o financeiro.', ['ambientes' => $errors]);
        }

        if ($newlyHeld !== []) {
            $this->log('critical', 'finatto-access: perdas de acesso retidas; confira e aplique com applyHeld().', ['ambientes' => $newlyHeld]);
        }
    }

    /**
     * @return Answer
     */
    private function consult(AccessRecord $record, bool $released): array
    {
        $class = $this->owner ?? throw new AccessException('Falta chamar FinattoAccess::configure().');
        $owner = $class::query()->find($record->owner_id) ?? throw new AccessException('Ambiente não encontrado.');

        try {
            $key = $record->getAttribute('key');
        } catch (Throwable) {
            $key = null;
        }

        if (! is_string($key)) {
            throw new AccessException('Não foi possível ler a chave guardada.');
        }

        return $this->client->ask($owner, $key, $record->enforces() && ! $released);
    }

    /**
     * Anota o erro na linha. Devolve false se a linha já mudou desde a consulta (por exemplo, a chave foi
     * trocada): o erro era da chave antiga e não conta.
     */
    private function noteError(AccessRecord $record, string $error): bool
    {
        try {
            return $record->newQuery()->where('id', $record->id)->where('revision', $record->revision)
                ->update(['last_error' => $error, 'checked_at' => now()]) > 0;
        } catch (Throwable) {
            return true; // Sem banco não há onde anotar; o aviso no log ainda vale.
        }
    }

    /**
     * Na primeira execução do dia, lembra da emergência ligada e das perdas retidas.
     */
    private function remind(): void
    {
        $release = $this->release();
        $held = AccessRecord::query()->whereNotNull('held')->pluck('owner_id')->all();

        if ($release !== null || $held !== []) {
            $this->log('warning', 'finatto-access: lembrete diário de emergência ligada ou perdas retidas.', [
                'emergencia_ligada_por' => $release?->started_by,
                'retidas' => $held,
            ]);
        }
    }

    /**
     * A emergência em andamento. Se não der para ler, segue como se não houvesse: o sync não pode parar por isso.
     */
    private function release(): ?AccessRelease
    {
        try {
            return AccessRelease::query()->whereNull('ended_at')->latest('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (Throwable) {
            // Um log com defeito não derruba o sync.
        }
    }
}
