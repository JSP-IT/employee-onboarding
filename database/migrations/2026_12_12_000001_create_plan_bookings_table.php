<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The desks and rooms booked from Office Booking of JSP-IT Business Suite for a newcomer's first days: one row per
 * day and attempt. `attempt` grows when the day's earlier booking was cancelled and a new one is made; it is part of
 * the idempotency key sent to Office Booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_bookings', function (Blueprint $table) {
            $table->id();
            $table->boolean('demo')->default(false);
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('attempt');
            $table->string('booking_id', 80);
            $table->string('resource_name', 150);
            $table->string('resource_location', 150)->nullable();
            $table->string('resource_type', 10);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->string('status', 10);
            $table->string('url', 500)->nullable();
            $table->foreignId('booked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['plan_id', 'date', 'attempt']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_bookings');
    }
};
