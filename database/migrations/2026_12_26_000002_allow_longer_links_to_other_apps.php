<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The links between the example records of the suite's apps (PUT /api/suite/demo/links) have at most 2,000 characters.
 * SQLite does not limit the length of a text, so there is nothing to change there.
 */
return new class extends Migration
{
    private const LINKS = [
        'plan_documents' => 'url',
    ];

    public function up(): void
    {
        $this->length(2000);
    }

    public function down(): void
    {
        $this->length(500);
    }

    private function length(int $length): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        foreach (self::LINKS as $table => $column) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string($column, $length)->nullable()->change());
        }
    }
};
