<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use PHPUnit\Framework\Attributes\Test;

/**
 * Os avisos do `access:sync` precisam chegar ao log do container (LOG_CHANNEL=stderr, LOG_LEVEL=warning),
 * agendado como o `schedule:run` o executa. Prova em um processo filho: no mesmo processo o stderr do
 * PHPUnit não dá para capturar, e o que importa é o que o `schedule:run` faz com a saída do agendado.
 */
final class ScheduleRunTest extends TestCase
{
    private string $database = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = tempnam(sys_get_temp_dir(), 'finatto-access-db-') ?: '';
        $this->assertNotSame('', $this->database);
    }

    protected function tearDown(): void
    {
        @unlink($this->database);

        parent::tearDown();
    }

    /**
     * Roda `php child-process.php <comando>` e devolve o que foi para o stderr.
     */
    private function stderrOf(string $command): string
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'stderr',
            'LOG_LEVEL' => 'warning',
            'LOG_STACK' => 'stderr',
        ]);
        unset($environment['FINATTO_TEST_DB']);

        $process = proc_open(
            [PHP_BINARY, __DIR__.'/fixtures/child-process.php', $command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            __DIR__.'/..',
            $environment,
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertStringNotContainsString('Fatal error', $stderr.$stdout, 'O processo filho quebrou: '.$stderr.$stdout);
        $this->assertStringNotContainsString('Exception', $stderr.$stdout, 'O processo filho quebrou: '.$stderr.$stdout);

        return $stderr;
    }

    #[Test]
    public function the_direct_command_reaches_stderr_so_the_harness_is_sound(): void
    {
        $stderr = $this->stderrOf('access:sync');

        $this->assertStringContainsString('ERROR: finatto-access: falha ao consultar o financeiro.', $stderr);
        $this->assertStringContainsString('CRITICAL: finatto-access: perdas de acesso retidas', $stderr);
    }

    #[Test]
    public function schedule_run_sends_the_sync_error_to_stderr(): void
    {
        $stderr = $this->stderrOf('schedule:run');

        $this->assertStringContainsString('ERROR: finatto-access: falha ao consultar o financeiro.', $stderr);
        $this->assertStringContainsString('999', $stderr, 'O ambiente com falha aparece no aviso.');
    }

    #[Test]
    public function schedule_run_sends_the_held_losses_critical_to_stderr(): void
    {
        $stderr = $this->stderrOf('schedule:run');

        $this->assertStringContainsString('CRITICAL: finatto-access: perdas de acesso retidas', $stderr);
    }
}
