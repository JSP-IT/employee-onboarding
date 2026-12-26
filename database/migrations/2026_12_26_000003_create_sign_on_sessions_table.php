<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The sessions that came from single sign-on, for the provider's sign-out notices (App\Oidc\SignOnSessions). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_on_sessions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('sid')->nullable()->index();
            $table->string('subject')->index();
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_on_sessions');
    }
};
