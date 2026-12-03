<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Models\AccessRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * Fala com o financeiro: monta a requisição, interpreta a resposta e só lança AccessException, com texto fixo.
 * Uma instância por execução (connect ou sync): o aviso do callback `report` sai no máximo uma vez nela.
 *
 * @phpstan-import-type Answer from AccessRecord
 */
final class FinanceiroClient
{
    /** Limite do corpo da resposta. Uma resposta de verdade tem poucas dezenas de bytes. */
    private const MAX_BODY = 64 * 1024;

    private bool $reportWarned = false;

    /**
     * @param  (Closure(Model): mixed)|null  $report
     */
    public function __construct(
        private readonly ?string $url,
        private readonly string $name,
        private readonly ?Closure $report,
    ) {}

    /**
     * @return Answer
     */
    public function ask(Model $owner, #[SensitiveParameter] string $key, bool $enforcing): array
    {
        $key = AccessRecord::cleanKey($key);

        if ($this->url === null) {
            throw new AccessException('O endereço do financeiro não está configurado.');
        }

        if (! str_starts_with($this->url, 'https://') && app()->environment('production')) {
            throw new AccessException('Em produção, o endereço do financeiro precisa ser https.');
        }

        $body = [
            'workspace' => ['id' => $owner->getKey(), 'name' => $this->ownerName($owner)],
            'report' => array_merge($this->usage($owner), ['enforcing' => $enforcing]),
        ];

        // Sem descompactar, e aborta a transferência quando o corpo passa do limite (o tempo total de 5 s continua valendo).
        $tooBig = false;
        $stopWhenTooBig = function (int $total, int $received) use (&$tooBig): void {
            if ($received > self::MAX_BODY) {
                $tooBig = true;

                throw new AccessException('A resposta do financeiro é grande demais.');
            }
        };

        try {
            $response = Http::withToken($key)->acceptJson()->timeout(5)->withoutRedirecting()
                ->withOptions(['decode_content' => false, 'progress' => $stopWhenTooBig])
                ->post($this->url.'/api/v1/access', $body);
        } catch (Throwable) {
            throw new AccessException($tooBig ? 'A resposta do financeiro é grande demais.' : 'Não foi possível falar com o financeiro.');
        }

        return match ($response->status()) {
            200 => AccessRecord::cleanAnswer($response->json()) ?? throw new AccessException('O financeiro enviou uma resposta inválida.'),
            401 => throw new AccessException('O financeiro não aceitou a chave.'),
            409 => throw new AccessException('A chave já está em uso em outro ambiente.'),
            default => throw new AccessException('O financeiro respondeu com erro (HTTP '.$response->status().').'),
        };
    }

    /**
     * O nome do ambiente. Se o atributo não puder ser lido, a consulta segue sem nome.
     */
    private function ownerName(Model $owner): string
    {
        try {
            $name = $owner->getAttribute($this->name);
        } catch (Throwable) {
            return '';
        }

        return is_scalar($name) ? (string) $name : '';
    }

    /**
     * Os números do callback `report`. Se ele falhar, segue sem eles e avisa uma vez.
     *
     * @return array<array-key, mixed>
     */
    private function usage(Model $owner): array
    {
        if ($this->report === null) {
            return [];
        }

        try {
            $usage = ($this->report)($owner);

            if (is_array($usage) && json_encode($usage) !== false) {
                return $usage;
            }
        } catch (Throwable) {
            // Cai no aviso abaixo.
        }

        if (! $this->reportWarned) {
            $this->reportWarned = true;

            try {
                Log::warning('finatto-access: o callback report falhou ou devolveu algo inútil; enviando só "enforcing".');
            } catch (Throwable) {
                // Um log com defeito não derruba a consulta.
            }
        }

        return [];
    }
}
