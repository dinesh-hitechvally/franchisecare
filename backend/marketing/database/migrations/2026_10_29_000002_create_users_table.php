<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete(); // the company this user belongs to
            $table->string('name');
            $table->string('email');
            $table->string('phone', 40)->nullable();
            $table->string('job_title', 120)->nullable();
            // App\Enums\Role, lowest first: a viewer only looks, an editor changes content, an admin also manages settings and people, the owner cannot be removed
            $table->enum('role', ['VIEWER', 'EDITOR', 'ADMIN', 'OWNER'])->default('ADMIN');
            // App\Enums\TwoFactorFrequency: how often a trusted browser is asked for a code once two-step verification is on
            $table->enum('two_factor_frequency', ['ALWAYS', 'DAILY', 'WEEKLY', 'MONTHLY'])->default('ALWAYS');
            // App\Enums\TwoFactorType / TwoFactorDelivery: the way shown first at sign-in, and whether the code goes only there or to every email / SMS way
            $table->enum('two_factor_preferred', ['TOTP', 'EMAIL', 'SMS'])->nullable();
            $table->enum('two_factor_delivery', ['PREFERRED', 'ALL'])->default('PREFERRED');
            $table->dateTime('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            // unique only among rows that are not deleted (MySQL ignores NULLs in a unique index)
            $table->string('email_active')->nullable()->virtualAs('CASE WHEN deleted_at IS NULL THEN `email` END');
            $table->unique('email_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
