<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polydock_app_instances', function (Blueprint $table): void {
            $table->boolean('is_protected')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('polydock_app_instances', function (Blueprint $table): void {
            $table->dropColumn('is_protected');
        });
    }
};
