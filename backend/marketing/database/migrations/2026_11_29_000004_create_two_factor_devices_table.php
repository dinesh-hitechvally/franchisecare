<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // A browser that entered a code and was trusted for a while (the user's two_factor_frequency says how long). Only a hash of its token is kept.
        Schema::create('two_factor_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('name', 120);                  // "Chrome on Windows", to recognise it in the list
            $table->dateTime('verified_at');              // when a code was last entered on it: the trust runs from here
            $table->dateTime('last_used_at')->nullable(); // last sign-in that skipped the code
            $table->dateTime('created_at')->nullable();

            $table->index(['user_id', 'verified_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_devices');
    }
};
