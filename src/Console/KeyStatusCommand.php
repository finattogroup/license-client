<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Console;

use Finatto\LicenseClient\Data\ActivatedKey;
use Finatto\LicenseClient\FinattoKey;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class KeyStatusCommand extends Command
{
    protected $signature = 'finatto-key:status';

    protected $description = 'Lista as chaves Finatto guardadas no banco, sem chamar a API';

    public function handle(FinattoKey $finattoKey): int
    {
        $rows = ActivatedKey::query()->orderBy('id')->get()->map(function (ActivatedKey $key) use ($finattoKey): array {
            try {
                $payload = $finattoKey->forOwnerId($key->owner_id)->stored();
            } catch (ModelNotFoundException) {
                $payload = null;
            }

            return [
                $key->owner_id,
                $key->serial,
                $payload === null ? ($key->token === null ? 'sem ativação' : 'token vencido') : $payload->state->value,
                $payload?->client['legal_name'] ?? '—',
                $payload?->validUntil?->toDateString() ?? '—',
                ($payload->accessLimit ?? '—').' / '.($payload->unitsLimit ?? '—'),
                $key->validated_at?->toDateTimeString() ?? '—',
            ];
        });

        $this->table(['Dono', 'Chave', 'Estado', 'Cliente', 'Válida até', 'Acessos / Unidades', 'Última validação'], $rows);

        return self::SUCCESS;
    }
}
