<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // One row per way a user has set up (or started to set up). Only confirmed rows count when signing in.
        Schema::create('two_factor_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['TOTP', 'EMAIL', 'SMS']);
            $table->text('secret')->nullable();                       // TOTP: the shared secret (encrypted)
            $table->string('phone', 40)->nullable();                  // SMS: where the code goes
            $table->dateTime('confirmed_at')->nullable();             // set once the person proved it works with a first code
            $table->unsignedBigInteger('last_used_step')->nullable(); // TOTP: the 30-second step last accepted, so one code cannot be used twice
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_methods');
    }
};
