<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finatto_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_id', 64)->unique();
            $table->string('serial', 17);
            $table->string('document', 14)->nullable();
            $table->string('instance_id');
            $table->text('token')->nullable();
            $table->text('jwks')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finatto_keys');
    }
};
