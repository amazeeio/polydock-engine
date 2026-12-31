<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_limits', function (Blueprint $table): void {
            $table->boolean('signups_paused')->default(false);
            $table->unsignedInteger('api_instance_daily_cap')->nullable();
        });

        Schema::table('user_remote_registrations', function (Blueprint $table): void {
            $table->string('ip_address', 45)->nullable()->index();
            $table->string('user_agent', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registration_limits', function (Blueprint $table): void {
            $table->dropColumn(['signups_paused', 'api_instance_daily_cap']);
        });

        Schema::table('user_remote_registrations', function (Blueprint $table): void {
            $table->dropIndex(['ip_address']);
            $table->dropColumn(['ip_address', 'user_agent']);
        });
    }
};
