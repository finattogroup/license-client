<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Console;

use Finatto\LicenseClient\FinattoKey;
use Finatto\LicenseClient\KeyException;
use Illuminate\Console\Command;

final class ValidateKeyCommand extends Command
{
    protected $signature = 'finatto-key:validate';

    protected $description = 'Valida na API todas as chaves Finatto ativadas';

    public function handle(FinattoKey $finattoKey): int
    {
        $results = $finattoKey->validateAll();

        foreach ($results as $ownerId => $result) {
            $outcome = $result instanceof KeyException
                ? "<fg=red>{$result->error}</> {$result->getMessage()}"
                : "<fg=green>{$result->state->value}</> {$result->serial}";

            $this->components->twoColumnDetail("Dono {$ownerId}", $outcome);
        }

        $failures = array_filter($results, fn (mixed $result): bool => $result instanceof KeyException);
        $this->components->info(count($results).' chaves validadas, '.count($failures).' com erro.');

        return $failures === [] ? self::SUCCESS : self::FAILURE;
    }
}
