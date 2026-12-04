<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\AccessException;
use Finatto\LicenseClient\Facades\FinattoAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Redirecionamento e limite de tempo só se provam com um servidor de verdade:
 * Http::fake não passa pelo Guzzle. Sobe `php -S` numa porta livre e encerra no fim.
 */
final class RealServerTest extends TestCase
{
    protected bool $fakeHttp = false;

    /** @var resource|null */
    private $process = null;

    private string $directory = '';

    private int $port = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/finatto-access-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                // O servidor embutido pode estar dormindo numa resposta lenta: mata o processo todo.
                posix_kill($status['pid'], 9); // SIGKILL, sem depender da extensão pcntl
            }
            proc_close($this->process);
        }

        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    private function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($probe, "Sem porta livre: $error");
        $this->port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
        fclose($probe);

        $marker = var_export($this->directory.'/target-hit', true);
        $valid = var_export(json_encode(['active' => false, 'modules' => ['tires' => false]]), true);
        file_put_contents($this->directory.'/router.php', <<<PHP
        <?php
        \$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
        \$port = \$_SERVER['SERVER_PORT'];
        \$auth = \$_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (\$auth === 'Bearer big-key') {
            header('Content-Type: application/json');
            echo '{"active":true,"modules":{"tires":true},"pad":"';
            for (\$i = 0; \$i < 100; \$i++) { echo str_repeat('a', 1 << 20); flush(); }
            echo '"}'; return;
        }
        if (\$auth === 'Bearer gzip-key') {
            header('Content-Type: application/json'); header('Content-Encoding: gzip');
            \$z = deflate_init(ZLIB_ENCODING_GZIP);
            echo deflate_add(\$z, '{"active":true,"modules":{"tires":true},"pad":"', ZLIB_NO_FLUSH);
            for (\$i = 0; \$i < 100; \$i++) { echo deflate_add(\$z, str_repeat('a', 1 << 20), ZLIB_NO_FLUSH); flush(); }
            echo deflate_add(\$z, '"}', ZLIB_FINISH); return;
        }
        if (str_starts_with(\$path, '/redirect307')) { header("Location: http://127.0.0.1:\$port/target/api/v1/access", true, 307); return; }
        if (str_starts_with(\$path, '/redirect')) { header("Location: http://127.0.0.1:\$port/target/api/v1/access", true, 302); return; }
        if (str_starts_with(\$path, '/target')) {
            file_put_contents($marker, (\$_SERVER['HTTP_AUTHORIZATION'] ?? '') . ' ' . file_get_contents('php://input'));
            header('Content-Type: application/json'); echo $valid; return;
        }
        if (str_starts_with(\$path, '/slow')) { sleep(30); header('Content-Type: application/json'); echo $valid; return; }
        header('Content-Type: application/json'); echo $valid;
        PHP);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$this->port, $this->directory.'/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }

        $this->fail('O servidor de teste não subiu.');
    }

    private function useServer(string $path): void
    {
        $this->configureAccess(url: 'http://127.0.0.1:'.$this->port.$path);
    }

    #[Test]
    public function a_working_server_is_queried_over_real_http(): void
    {
        $this->useServer('/ok');
        $this->addAnsweredRecord(null, $this->answer(), 'observe');

        FinattoAccess::sync();

        $this->assertNull($this->row()['last_error']);
        $this->assertSame(['active' => false, 'modules' => ['tires' => false]], $this->row()['answer']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function redirects(): array
    {
        return ['found (302)' => ['/redirect'], 'temporary (307)' => ['/redirect307']];
    }

    #[Test]
    #[DataProvider('redirects')]
    public function a_redirect_is_not_followed_so_the_key_never_reaches_another_address(string $path): void
    {
        $this->useServer($path);
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => self::KEY]);

        FinattoAccess::sync();

        $this->assertFileDoesNotExist($this->directory.'/target-hit', 'O destino do redirecionamento recebeu a requisição.');
        $this->assertSame($this->answer(), $this->row()['answer']);
        $this->assertNotNull($this->row()['last_error']);
        $this->assertNoSecretLeaked();
    }

    #[Test]
    public function connect_does_not_follow_a_redirect_either(): void
    {
        $this->useServer('/redirect');

        try {
            FinattoAccess::connect($this->workspace, self::KEY);
            $this->fail('Devia lançar AccessException.');
        } catch (AccessException $e) {
            $this->assertStringNotContainsString(self::KEY, (string) $e);
        }

        $this->assertFileDoesNotExist($this->directory.'/target-hit');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('finatto_access')->count());
    }

    #[Test]
    public function a_slow_server_is_given_up_on_after_about_five_seconds(): void
    {
        $this->useServer('/slow');
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');

        $started = microtime(true);
        FinattoAccess::sync();
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(8.0, $elapsed, 'O limite total é de 5 segundos.');
        $this->assertGreaterThan(3.0, $elapsed, 'Não desiste antes de esperar.');
        $this->assertSame($this->answer(), $this->row()['answer']);
        $this->assertNotNull($this->row()['last_error']);
        $this->assertToday($this->row()['checked_at']);
    }

    #[Test]
    public function a_slow_server_does_not_hold_connect_for_long(): void
    {
        $this->useServer('/slow');

        $started = microtime(true);
        try {
            FinattoAccess::connect($this->workspace, self::KEY);
            $this->fail('Devia lançar AccessException.');
        } catch (AccessException) {
            // esperado
        }

        $this->assertLessThan(8.0, microtime(true) - $started);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hugeBodies(): array
    {
        return ['plain, 100 MiB' => ['big-key'], 'gzip, 100 MiB when unpacked' => ['gzip-key']];
    }

    #[Test]
    #[DataProvider('hugeBodies')]
    public function a_huge_200_body_is_dropped_without_growing_memory_and_the_next_environment_is_still_queried(string $key): void
    {
        $second = $this->makeWorkspace(null, 'Segundo ambiente');
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => $key]);
        $this->addAnsweredRecord($second, $this->answer(), 'observe', ['key' => 'ok-key']);
        $this->useServer('/ok');
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');

        try {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            FinattoAccess::sync();
            $growth = memory_get_peak_usage() - $before;
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertLessThan(40 * 1024 * 1024, $growth, 'O pico de memória não pode acompanhar o tamanho do corpo.');
        $this->assertSame($this->answer(), $this->row()['answer'], 'A resposta anterior fica.');
        $this->assertNotNull($this->row()['last_error']);
        $this->assertLessThan(200, strlen($this->text($this->row()['last_error'])));
        $this->assertToday($this->row()['checked_at']);
        $this->assertSame(['active' => false, 'modules' => ['tires' => false]], $this->row($second)['answer'], 'O próximo ambiente foi consultado.');
    }
}
