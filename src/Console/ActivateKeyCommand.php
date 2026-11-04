<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Console;

use Finatto\LicenseClient\FinattoKey;
use Finatto\LicenseClient\KeyException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class ActivateKeyCommand extends Command
{
    protected $signature = 'finatto-key:activate
        {owner : ID do dono da chave, como o workspace}
        {key : Chave no formato FNTCH-XXXXX-XXXXX}
        {document? : CNPJ do cliente no financeiro. Omita em chave de desenvolvimento}
        {--instance= : Identificador da instância. Padrão: host do APP_URL com o dono}';

    protected $description = 'Ativa uma chave Finatto para um dono, como um workspace';

    public function handle(FinattoKey $finattoKey): int
    {
        $owner = $this->argument('owner');
        $key = $this->argument('key');
        $document = $this->argument('document');
        $instance = $this->option('instance');

        try {
            $payload = $finattoKey->forOwnerId(is_string($owner) ? $owner : '')->activate(
                is_string($key) ? $key : '',
                is_string($document) ? $document : null,
                is_string($instance) && $instance !== '' ? $instance : null,
            );
        } catch (ModelNotFoundException) {
            $this->components->error('Dono '.(is_string($owner) ? $owner : '').' não encontrado.');

            return self::FAILURE;
        } catch (KeyException $exception) {
            $this->components->error("{$exception->error}: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->components->info("Chave {$payload->serial} ativada. Estado: {$payload->state->value}.");

        return self::SUCCESS;
    }
}
