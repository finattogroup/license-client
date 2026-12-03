<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use RuntimeException;

/**
 * Erro que a pessoa pode ler. A mensagem nunca leva a chave nem o corpo recebido do financeiro.
 */
final class AccessException extends RuntimeException {}
