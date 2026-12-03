<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finatto_access', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_id', 64)->unique();
            $table->text('key');
            $table->string('mode')->default('observe');
            $table->text('answer')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->text('held')->nullable();
            $table->dateTime('lost_at')->nullable();
            $table->string('last_error')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });

        Schema::create('finatto_access_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('started_by');
            $table->text('reason');
            $table->dateTime('started_at');
            $table->string('ended_by')->nullable();
            $table->dateTime('ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finatto_access_releases');
        Schema::dropIfExists('finatto_access');
    }
};
