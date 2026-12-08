<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks sent from another app of JSP-IT Business Suite (POST /api/suite/tasks) remember where they came from (the
 * app, the title of the item there and its address) and the caller's idempotency key, so that the same key from the
 * same person gives the same task again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_tasks', function (Blueprint $table) {
            $table->string('source_app', 40)->nullable();
            $table->string('source_title', 200)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->foreignId('idempotency_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['idempotency_user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('plan_tasks', function (Blueprint $table) {
            $table->dropUnique(['idempotency_user_id', 'idempotency_key']);
            $table->dropConstrainedForeignId('idempotency_user_id');
            $table->dropColumn(['source_app', 'source_title', 'source_url', 'idempotency_key']);
        });
    }
};
