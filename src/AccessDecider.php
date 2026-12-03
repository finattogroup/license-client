<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Decide se uma requisição passa. Vive uma requisição (scoped), nunca usa a rede
 * e nunca bloqueia por erro: só um "não" válido, já guardado, bloqueia.
 */
final class AccessDecider
{
    private ?bool $released = null;

    /** @var array<string, AccessRecord|null> */
    private array $records = [];

    /** @var array<string, true> */
    private array $noted = [];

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
     * Registra o "não" que passou, uma vez por dono e módulo na requisição.
     */
    private function note(string $id, ?string $module): void
    {
        $once = $id.'|'.$module;

        if (isset($this->noted[$once])) {
            return;
        }

        $this->noted[$once] = true;
        Log::info('finatto-access: acesso que seria negado, mas passou.', [
            'owner' => $id,
            'module' => $module,
            'route' => Route::current()?->uri(),
        ]);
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
