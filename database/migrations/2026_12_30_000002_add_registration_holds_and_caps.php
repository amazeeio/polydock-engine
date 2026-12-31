<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_remote_registrations', function (Blueprint $table): void {
            // Set once a signup may provision a trial; the caps count these.
            $table->timestamp('admitted_at')->nullable()->index();
            $table->timestamp('held_at')->nullable()->index();
            $table->string('held_reason')->nullable();
            // Set when an admin lets a held signup through, bypassing the checks.
            $table->timestamp('approved_at')->nullable();
        });

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->unsignedInteger('daily_registration_cap')->nullable();
            $table->unsignedInteger('weekly_registration_cap')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_remote_registrations', function (Blueprint $table): void {
            $table->dropColumn(['admitted_at', 'held_at', 'held_reason', 'approved_at']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn(['daily_registration_cap', 'weekly_registration_cap']);
        });
    }
};
