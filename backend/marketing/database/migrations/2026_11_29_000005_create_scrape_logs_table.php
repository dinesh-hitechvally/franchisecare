<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // One row for every person the crawler found, and for every page it tried to read, whatever happened to it.
        Schema::create('scrape_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete(); // the person it became, when there is one
            $table->enum('status', ['ADDED', 'UPDATED', 'SKIPPED', 'FAILED', 'FETCHED', 'BLOCKED', 'UNREACHABLE', 'SEARCHED', 'DISCOVERED']);
            $table->string('email')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('name')->nullable();
            $table->string('source_url', 500)->nullable();   // the page it was found on
            $table->string('scraper', 80)->nullable();       // who found it (the Crawler)
            $table->string('domain', 190)->nullable();       // the website the crawler was searching
            $table->string('message', 500)->nullable();      // why it was skipped or failed, or what was done
            $table->dateTime('created_at')->useCurrent();

            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'domain']);
            $table->index('created_at'); // the nightly clean-up (data:prune) deletes by date
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scrape_logs');
    }
};
