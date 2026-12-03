<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Console;

use Finatto\LicenseClient\FinattoAccess;
use Illuminate\Console\Command;

final class ReleaseCommand extends Command
{
    protected $signature = 'access:release {--by= : Quem está fazendo} {--reason= : Motivo da emergência} {--off : Desliga a emergência}';

    protected $description = 'Liga ou desliga a emergência: com ela ligada, todo mundo passa';

    public function handle(FinattoAccess $access): int
    {
        $by = $this->value('by', 'Quem está fazendo isso?');
        $off = $this->option('off') === true;
        $reason = $off ? '' : $this->value('reason', 'Qual o motivo da emergência?');

        $missing = array_keys(array_filter(['--by' => $by === '', '--reason' => $reason === '' && ! $off]));

        if ($missing !== []) {
            $this->error('Faltou informar: '.implode(' e ', $missing).'.');

            return self::FAILURE;
        }

        if ($off) {
            $access->endRelease($by);
            $this->info('Emergência desligada.');
        } else {
            $access->release($by, $reason);
            $this->info('Emergência ligada: todos passam até desligar com --off.');
        }

        return self::SUCCESS;
    }

    /**
     * O valor da opção; se faltou e há alguém para responder, pergunta.
     */
    private function value(string $option, string $question): string
    {
        $value = $this->option($option);
        $value = is_string($value) ? trim($value) : '';

        if ($value === '' && $this->input->isInteractive()) {
            $typed = $this->ask($question);
            $value = is_string($typed) ? trim($typed) : '';
        }

        return $value;
    }
}
