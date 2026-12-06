<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Single sign-on: users are linked to the provider's subject, and users created by single sign-on have no password. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('oidc_subject')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['oidc_subject']);
            $table->dropColumn('oidc_subject');
        });
        foreach (DB::table('users')->whereNull('password')->pluck('id') as $id) {
            DB::table('users')->where('id', $id)->update(['password' => Hash::make(Str::random(64))]);
        }
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable(false)->change();
        });
    }
};
