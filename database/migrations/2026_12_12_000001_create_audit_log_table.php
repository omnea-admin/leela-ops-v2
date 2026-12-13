<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only record of every change made through the Leela services (same shape as the table in
 * omnea/leela-modules). Skipped when it already exists, so the two packages can share one database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_log')) {
            return;
        }
        Schema::create('audit_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('at', 3);
            $table->string('actor', 191);
            $table->char('request_id', 36)->nullable();
            $table->string('entity_table', 64);
            $table->string('entity_id', 64);
            $table->string('action', 32);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('note')->nullable();
            $table->index(['entity_table', 'entity_id', 'id']);
            $table->index('request_id');
        });
    }

    public function down(): void
    {
        // Left in place: the table may be shared with omnea/leela-modules.
    }
};
