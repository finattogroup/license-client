<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Decide se uma requisição passa. Vive uma requisição (scoped), nunca fala com o financeiro
 * e nunca bloqueia por erro: só um "não" válido, já guardado, bloqueia.
 */
final class AccessDecider
{
    /** Segundos entre dois registros do mesmo "não" (ambiente e módulo). */
    private const NOTE_EVERY = 3600;

    private ?bool $released = null;

    /** @var array<string, AccessRecord|null> */
    private array $records = [];

    /** @var array<string, true> */
    private array $noted = [];

    /** O cache falhou: não tenta de novo nesta requisição (cada tentativa pode esperar um timeout). */
    private bool $cacheDown = false;

    /** Já registramos o erro desta requisição. */
    private bool $failed = false;

    /** Uma leitura do banco falhou: até o fim da requisição, tudo passa. */
    private bool $unreadable = false;

    /**
     * @param  Closure(): bool  $passes  Quem sempre passa. Perguntado a cada checagem.
     * @param  Closure(): ?string  $ownerId  O id do dono. Sem dono (null), passa.
     */
    public function allows(Closure $passes, Closure $ownerId, ?string $module): bool
    {
        if ($this->unreadable) {
            return true;
        }

        try {
            return $this->decide($passes, $ownerId, $module);
        } catch (Throwable $e) {
            $this->fail($e);

            return true;
        }
    }

    /**
     * @param  Closure(): bool  $passes
     * @param  Closure(): ?string  $ownerId
     */
    private function decide(Closure $passes, Closure $ownerId, ?string $module): bool
    {
        if ($passes() || $this->released()) {
            return true;
        }

        $id = $ownerId();

        if ($id === null) {
            return true;
        }

        $record = $this->record($id);
        $answer = $record?->validAnswer();

        if ($record === null || $answer === null) {
            return true;
        }

        $mode = AccessMode::from($record->mode);

        if (AccessRecord::can($answer, $module)) {
            return true;
        }

        $blocks = match ($mode) {
            AccessMode::Observe => false,
            AccessMode::BlockSuspended => ! $answer['active'],
            AccessMode::BlockModules => true,
        };

        if (! $blocks) {
            $this->note($id, $module);
        }

        return ! $blocks;
    }

    private function record(string $id): ?AccessRecord
    {
        if (! array_key_exists($id, $this->records)) {
            try {
                $this->records[$id] = AccessRecord::query()->select(['id', 'owner_id', 'mode', 'answer'])->where('owner_id', $id)->first();
            } catch (Throwable $e) {
                $this->unreadable = true;

                throw $e;
            }
        }

        return $this->records[$id];
    }

    private function released(): bool
    {
        if ($this->released === null) {
            try {
                $this->released = AccessRelease::query()->whereNull('ended_at')->exists();
            } catch (Throwable $e) {
                $this->unreadable = true;

                throw $e;
            }
        }

        return $this->released;
    }

    /**
     * Registra o "não" que passou: uma vez por dono e módulo na requisição e, com o cache, uma vez por hora
     * entre requisições e processos. Sem cache, registra uma vez por requisição. Nunca lança.
     */
    private function note(string $id, ?string $module): void
    {
        $once = $id.'|'.$module;

        if (isset($this->noted[$once])) {
            return;
        }

        $this->noted[$once] = true;

        $route = Route::current()?->uri();

        try {
            // Nada de cache com transação aberta: com o cache no banco, um erro dele a desfaria.
            DB::afterCommit(fn () => $this->write($id, $module, $route));
        } catch (Throwable) {
            // Registrar é secundário: nunca muda a decisão.
        }
    }

    private function write(string $id, ?string $module, ?string $route): void
    {
        $key = 'finatto-access:noted:'.sha1($id.'|'.$module);

        if ($this->recentlyNoted($key)) {
            return;
        }

        try {
            Log::warning('finatto-access: acesso que seria negado, mas passou.', ['owner' => $id, 'module' => $module, 'route' => $route]);
        } catch (Throwable) {
            // Não saiu: a próxima requisição tenta de novo.
            $this->forgetNoted($key);
        }
    }

    /**
     * Marca o registro e diz se outra requisição já o fez na última hora. Com o cache com defeito, não.
     */
    private function recentlyNoted(string $key): bool
    {
        if ($this->cacheDown) {
            return false;
        }

        try {
            // add() também devolve falso quando não consegue gravar: só vale se a marca existe.
            return ! Cache::add($key, true, self::NOTE_EVERY) && Cache::has($key);
        } catch (Throwable) {
            $this->cacheDown = true;

            return false;
        }
    }

    private function forgetNoted(string $key): void
    {
        if ($this->cacheDown) {
            return;
        }

        try {
            Cache::forget($key);
        } catch (Throwable) {
            $this->cacheDown = true;
        }
    }

    /**
     * Registra o erro uma vez por requisição. Um log com defeito não pode bloquear nem estourar.
     */
    private function fail(Throwable $e): void
    {
        if ($this->failed) {
            return;
        }

        $this->failed = true;

        try {
            Log::error('finatto-access: erro ao decidir o acesso; o acesso foi liberado.', ['erro' => $e::class, 'arquivo' => $e->getFile(), 'linha' => $e->getLine()]);
        } catch (Throwable) {
            // Nada a fazer.
        }
    }
}
