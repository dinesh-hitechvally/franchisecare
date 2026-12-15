<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // What people bought, as the platforms report it (a successful Stripe payment, for now). It tells a first purchase from a repeat one, which
        // starts the "makes a purchase" workflows, and is the base for spend-based segments later.
        Schema::create('person_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('integration_id')->default(0);
            $table->string('platform', 30);
            $table->string('external_id', 191);                  // the platform's id of the payment: the same one arriving twice (a webhook retried) is one purchase
            $table->decimal('amount', 10, 2)->default(0);   // in the currency's smallest unit (cents)
            $table->char('currency', 3)->nullable();
            $table->dateTime('purchased_at');
            $table->dateTime('created_at')->nullable();

            $table->unique(['integration_id', 'external_id']);
            $table->index(['person_id', 'purchased_at']);
            $table->index(['company_id', 'purchased_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_purchases');
    }
};
