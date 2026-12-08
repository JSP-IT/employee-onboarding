<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The example data of JSP Business Suite (/api/suite/demo) marks every row it adds, so that it can be removed again
 * without touching real data. On the settings row the mark means that the demo filled in the empty organisation name.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = ['users', 'templates', 'template_stages', 'template_tasks', 'plans', 'plan_stages', 'plan_tasks', 'settings'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('demo')->default(false)->index();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['demo']);
                $table->dropColumn('demo');
            });
        }
    }
};
