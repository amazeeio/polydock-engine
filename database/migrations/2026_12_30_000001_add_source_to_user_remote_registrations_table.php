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
            // Where the signup came from, e.g. "api: aws-marketplace" or "form: my-form".
            $table->string('source')->nullable()->index();
            // No foreign key: the trail must survive the token being revoked.
            $table->unsignedBigInteger('api_token_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('user_remote_registrations', function (Blueprint $table): void {
            $table->dropColumn(['source', 'api_token_id']);
        });
    }
};
