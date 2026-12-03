<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

/**
 * O que o software faz com um "não" do financeiro. Vale para qualquer software que use o pacote.
 */
enum AccessMode: string
{
    /** Só registra no log. Nunca bloqueia. */
    case Observe = 'observe';

    /** Bloqueia o ambiente suspenso. "Não" de módulo só é registrado. */
    case BlockSuspended = 'block_suspended';

    /** Bloqueia o ambiente suspenso e cada módulo que não foi contratado. */
    case BlockModules = 'block_modules';
}
