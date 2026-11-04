<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $nome
 */
final class Workspace extends Model
{
    protected $table = 'workspaces';

    protected $fillable = ['nome'];
}
