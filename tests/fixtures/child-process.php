<?php

declare(strict_types=1);

/**
 * Processo filho dos testes de agendamento: sobe a aplicação de teste com o pacote, prepara um banco SQLite
 * (4 perdas e 1 ambiente que não existe) e roda o comando dado, como o `php artisan` faria.
 * Uso: php child-process.php <comando> (o banco vem de DB_DATABASE)
 */

use Finatto\LicenseClient\Facades\FinattoAccess;
use Finatto\LicenseClient\FinattoAccessServiceProvider;
use Finatto\LicenseClient\Tests\Workspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

[, $command] = $argv ?? ['', ''];

$app = Application::create(options: ['extra' => ['providers' => [FinattoAccessServiceProvider::class]]]);
$app->make(Kernel::class)->bootstrap();

config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'app.cipher' => 'AES-256-CBC']);

Artisan::call('migrate', ['--force' => true]);
Schema::create('workspaces', function (Blueprint $table): void {
    $table->id();
    $table->string('nome');
    $table->timestamps();
});

// Minuto 03: o horário em que `3-59/10 * * * *` dispara. Hoje já foi checado, então não há lembrete diário.
Carbon::setTestNow('2026-12-03 12:03:00');
$now = now()->toDateTimeString();
$answer = json_encode(['active' => true, 'modules' => ['tires' => true]], JSON_THROW_ON_ERROR);

foreach ([1, 2, 3, 4, 999] as $id) {
    if ($id !== 999) {
        (new Workspace)->forceFill(['id' => $id, 'nome' => "Ambiente $id"])->save();
    }

    DB::table('finatto_access')->insert([
        'owner_id' => (string) $id, 'key' => Crypt::encryptString('key-'.$id), 'mode' => 'observe',
        'answer' => $answer, 'answered_at' => $now, 'checked_at' => $now, 'revision' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
}

Http::preventStrayRequests();
Http::fake(fn () => Http::response(['active' => false, 'modules' => ['tires' => false]]));
FinattoAccess::configure('https://financeiro.test', Workspace::class);

exit(Artisan::call($command));
