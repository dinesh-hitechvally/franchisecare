<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('click_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_log_id')->constrained()->cascadeOnDelete(); // clicks only exist for emails
            $table->unsignedBigInteger('campaign_id')->nullable()->index();
            $table->text('url');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('deleted_at')->nullable();
            $table->index('created_at'); // the nightly clean-up (data:prune) deletes by date
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('click_events');
    }
};
