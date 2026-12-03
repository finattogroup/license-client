<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Models;

use Finatto\LicenseClient\AccessException;
use Finatto\LicenseClient\AccessMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A situação de um ambiente: a chave, o modo e a última resposta válida do financeiro.
 *
 * @phpstan-type Answer array{active: bool, modules: array<string, bool>}
 *
 * @property int $id
 * @property string $owner_id
 * @property string $key Cifrada no banco; ler pode lançar se a APP_KEY mudou.
 * @property string $mode
 * @property mixed $answer Resposta em vigor. Use validAnswer().
 * @property Carbon|null $answered_at
 * @property mixed $held Resposta retida, esperando applyHeld().
 * @property Carbon|null $lost_at
 * @property string|null $last_error
 * @property Carbon|null $checked_at
 * @property int $revision
 */
final class AccessRecord extends Model
{
    protected $table = 'finatto_access';

    protected $hidden = ['key'];

    protected $casts = [
        'key' => 'encrypted',
        'answer' => 'array',
        'held' => 'array',
        'answered_at' => 'datetime',
        'lost_at' => 'datetime',
        'checked_at' => 'datetime',
        'revision' => 'integer',
    ];

    /**
     * Devolve a resposta só com `active` e `modules`, ou null se ela não for válida:
     * `active` bool; `modules` com nome e bool, sem ficar vazio; e algum módulo ligado quando `active` é true.
     *
     * @return Answer|null
     */
    public static function cleanAnswer(mixed $value): ?array
    {
        $active = is_array($value) ? ($value['active'] ?? null) : null;
        $modules = is_array($value) ? ($value['modules'] ?? null) : null;

        if (! is_bool($active) || ! is_array($modules) || $modules === []) {
            return null;
        }

        $clean = [];

        foreach ($modules as $name => $on) {
            if (! is_string($name) || ! is_bool($on)) {
                return null;
            }

            $clean[$name] = $on;
        }

        return $active && ! in_array(true, $clean, true) ? null : ['active' => $active, 'modules' => $clean];
    }

    /**
     * A chave sem espaços nas pontas, só ASCII visível: o Guzzle põe o valor do header na mensagem de erro.
     */
    public static function cleanKey(#[SensitiveParameter] string $key): string
    {
        $key = trim($key);

        return preg_match('/^[\x21-\x7E]+$/D', $key) === 1 ? $key : throw new AccessException('A chave tem caracteres que não são permitidos.');
    }

    /**
     * Sem resposta, tudo passa. Módulo que a resposta não cita também passa.
     *
     * @param  Answer|null  $answer
     */
    public static function can(?array $answer, ?string $module = null): bool
    {
        return $answer === null || ($answer['active'] && ($module === null || ($answer['modules'][$module] ?? true)));
    }

    /**
     * @return Answer|null
     */
    public function validAnswer(): ?array
    {
        return self::cleanAnswer($this->answer);
    }

    /**
     * Um modo desconhecido conta como Observar: não bloqueia, então o aviso ao financeiro não o promete.
     */
    public function enforces(): bool
    {
        $mode = AccessMode::tryFrom($this->mode);

        return $mode !== null && $mode !== AccessMode::Observe;
    }
}
