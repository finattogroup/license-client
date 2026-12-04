<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use SensitiveParameter;
use Throwable;

/**
 * Porta de entrada do pacote: guarda a configuração e entrega o trabalho.
 * Decidir (AccessDecider), falar com o financeiro (FinanceiroClient), gravar e travar (AccessStore)
 * e rodar o sync (AccessSync) ficam em classes próprias.
 */
final class FinattoAccess
{
    private ?string $url = null;

    /** @var class-string<Model>|null */
    private ?string $owner = null;

    private string $name = 'name';

    private ?Closure $report = null;

    private ?Closure $passes = null;

    /**
     * Chame no boot da aplicação. URL vazia não dá erro: o pacote só não consulta.
     *
     * @param  class-string<Model>  $owner  Model do ambiente (workspace).
     * @param  string  $name  Atributo com o nome do ambiente.
     * @param  (Closure(Model): mixed)|null  $report  Números de uso enviados ao financeiro.
     * @param  (Closure(): mixed)|null  $passes  Devolve algo verdadeiro para quem sempre passa (ex.: equipe interna).
     */
    public function configure(?string $url, string $owner, string $name = 'name', ?Closure $report = null, ?Closure $passes = null): void
    {
        $url = rtrim(trim((string) $url), '/');

        $this->url = $url === '' ? null : $url;
        $this->owner = $owner;
        $this->name = $name;
        $this->report = $report;
        $this->passes = $passes;
    }

    /**
     * Pode passar? Nunca lança e nunca fala com o financeiro.
     */
    public function allows(Model|int|string|null $owner, ?string $module = null): bool
    {
        try {
            return app(AccessDecider::class)->allows(
                fn (): bool => $this->passes !== null && (bool) ($this->passes)(),
                fn (): ?string => $owner === null ? null : $this->ownerId($owner),
                $module,
            );
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Consulta o financeiro com a chave e guarda a resposta. Lança AccessException se não der;
     * nesse caso nada muda (a chave antiga continua).
     */
    public function connect(Model $owner, #[SensitiveParameter] string $key): AccessRecord
    {
        $id = $this->ownerId($owner);
        $key = AccessRecord::cleanKey($key);
        $enforcing = $this->for($id)?->enforces() === true && $this->currentRelease() === null;

        $answer = $this->client()->ask($owner, $key, $enforcing);
        $record = (new AccessStore)->connect($id, $key, $answer);
        $this->forget();

        return $record;
    }

    public function for(Model|int|string $owner): ?AccessRecord
    {
        return AccessRecord::query()->where('owner_id', $this->ownerId($owner))->first();
    }

    public function setMode(Model|int|string $owner, AccessMode $mode): void
    {
        $record = $this->for($owner) ?? throw new AccessException('Este ambiente ainda não tem chave conectada.');
        $record->forceFill(['mode' => $mode->value])->save();
        $this->forget();
    }

    /**
     * Ambientes com uma perda retida, esperando applyHeld().
     *
     * @return Collection<int, AccessRecord>
     */
    public function held(): Collection
    {
        return AccessRecord::query()->whereNotNull('held')->orderBy('id')->get();
    }

    /**
     * Aplica a perda retida deste ambiente. Sem nada retido, não faz nada.
     * `$seen` é a retida que a pessoa viu (`$record->held`): se ela mudou, lança AccessException e nada muda.
     *
     * @param  array<array-key, mixed>  $seen
     */
    public function applyHeld(Model|int|string $owner, array $seen): void
    {
        (new AccessStore)->applyHeld($this->ownerId($owner), $seen);
        $this->forget();
    }

    /**
     * Emergência: liga a liberação de todos os ambientes.
     */
    public function release(string $by, string $reason): void
    {
        $by = trim($by);
        $reason = trim($reason);

        if ($by === '' || $reason === '') {
            throw new AccessException('Informe quem está ligando a emergência e o motivo.');
        }

        AccessRelease::query()->forceCreate(['started_by' => $by, 'reason' => $reason, 'started_at' => now()]);
        $this->forget();
    }

    public function endRelease(string $by): void
    {
        $by = trim($by);

        if ($by === '') {
            throw new AccessException('Informe quem está desligando a emergência.');
        }

        AccessRelease::query()->whereNull('ended_at')->update(['ended_by' => $by, 'ended_at' => now()]);
        $this->forget();
    }

    public function currentRelease(): ?AccessRelease
    {
        return AccessRelease::query()->whereNull('ended_at')->latest('id')->first();
    }

    /**
     * Consulta o financeiro para cada ambiente. Um erro não para os outros.
     */
    public function sync(): void
    {
        (new AccessSync($this->owner, $this->client(), new AccessStore))->run();
        $this->forget();
    }

    private function client(): FinanceiroClient
    {
        return new FinanceiroClient($this->url, $this->name, $this->report);
    }

    private function ownerId(Model|int|string $owner): string
    {
        if (! $owner instanceof Model) {
            return (string) $owner;
        }

        if ($this->owner === null || ! $owner instanceof $this->owner) {
            throw new AccessException('O dono não é do tipo configurado em FinattoAccess::configure().');
        }

        $key = $owner->getKey();

        return is_scalar($key) ? (string) $key : throw new AccessException('O dono não tem chave.');
    }

    /**
     * Apaga a memória do AccessDecider: a próxima checagem lê o banco de novo.
     */
    private function forget(): void
    {
        app()->forgetInstance(AccessDecider::class);
    }
}
