<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // The websites the crawler searches for contact details: the ones somebody listed (an allow-list), and the ones it found by itself
        // (through a web search or a link) while no website is listed.
        Schema::create('scrape_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);                                       // where the search starts, e.g. https://example.com
            $table->string('host', 190);                                      // example.com (one row per website)
            $table->enum('source', ['LISTED', 'FOUND'])->default('LISTED');    // LISTED: added by hand. FOUND: discovered by the crawler
            $table->string('found_via', 255)->nullable();                     // FOUND: the search words, or the website whose page linked to it
            $table->enum('status', ['ACTIVE', 'PAUSED'])->default('ACTIVE'); // paused sites are not searched, by hand or by schedule
            $table->enum('run_state', ['IDLE', 'QUEUED', 'RUNNING'])->default('IDLE');
            $table->dateTime('last_run_at')->nullable();
            $table->string('last_result', 500)->nullable();                   // "5 pages read: 3 people added, 1 updated"
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['company_id', 'host']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scrape_domains');
    }
};
