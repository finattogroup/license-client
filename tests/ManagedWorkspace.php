<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Illuminate\Database\Eloquent\Model;

/**
 * Model de dono que não é final, para provar que uma subclasse também é aceita.
 *
 * @property int $id
 * @property string $nome
 */
class ManagedWorkspace extends Model
{
    protected $table = 'workspaces';

    protected $fillable = ['nome'];
}
