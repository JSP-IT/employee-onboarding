<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The person of Staff Manager that a plan was made for (GET /api/suite/newcomers): the app, the person's id there and
 * the address of their page. One plan for each, which the database makes sure of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('source_app', 40)->nullable();
            $table->string('source_id', 80)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->unique(['source_app', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropUnique(['source_app', 'source_id']);
            $table->dropColumn(['source_app', 'source_id', 'source_url']);
        });
    }
};
