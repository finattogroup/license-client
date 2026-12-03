<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Illuminate\Database\Eloquent\Model;

/**
 * Dono com chave de texto, para provar que o tipo original da chave é mantido.
 *
 * @property string $code
 * @property string $nome
 */
final class Tenant extends Model
{
    protected $table = 'tenants';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['code', 'nome'];
}
