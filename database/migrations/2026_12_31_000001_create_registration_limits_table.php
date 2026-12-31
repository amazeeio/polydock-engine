<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Holds one row (id 1). An empty column means: use the environment default.
        Schema::create('registration_limits', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('daily_cap')->nullable();
            $table->unsignedInteger('weekly_cap')->nullable();
            $table->unsignedInteger('lookalike_days')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_limits');
    }
};
