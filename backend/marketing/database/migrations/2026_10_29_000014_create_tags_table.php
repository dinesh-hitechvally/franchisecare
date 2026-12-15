<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('color', 9)->default('#3f51b5');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();

            $table->string('name_active')->nullable()->virtualAs('CASE WHEN deleted_at IS NULL THEN `name` END'); // unique only among rows that are not deleted
            $table->unique(['company_id', 'name_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tags');
    }
};
