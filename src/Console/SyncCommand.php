<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Console;

use Finatto\LicenseClient\FinattoAccess;
use Illuminate\Console\Command;

final class SyncCommand extends Command
{
    protected $signature = 'access:sync';

    protected $description = 'Consulta o financeiro e atualiza o acesso de cada ambiente';

    public function handle(FinattoAccess $access): int
    {
        $access->sync();
        $this->info('Consulta ao financeiro concluída.');

        return self::SUCCESS;
    }
}
