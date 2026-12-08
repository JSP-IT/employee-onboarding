<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last import of a JSP-IT Business Suite export (POST /api/suite/import): the export's id, which GET
 * /api/suite/import gives as `importedFrom`, and when it was imported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('suite_import_id', 100)->nullable();
            $table->timestamp('suite_imported_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['suite_import_id', 'suite_imported_at']);
        });
    }
};
