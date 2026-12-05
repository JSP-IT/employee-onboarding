<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('organization_name', 200)->nullable();
            $table->unsignedSmallInteger('due_soon_days')->default(3);
            $table->unsignedSmallInteger('retention_months')->default(24);
            $table->timestamp('last_purge_at')->nullable();
            $table->timestamps();
        });

        // Reusable templates. A plan copies the stages and tasks of its templates when it is created, so later
        // template changes never alter existing plans.
        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('template_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('template_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_stage_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('instructions')->nullable();
            $table->string('resource_url', 500)->nullable();
            $table->string('kind', 20)->default('task');
            $table->string('responsible', 20)->default('employee');
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->smallInteger('due_offset')->default(0);
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->boolean('requires_confirmation')->default(false);
            $table->timestamps();
        });

        // Only the personal data an onboarding needs: a name, an optional job title and team, and the start date.
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('employee_name', 150);
            $table->foreignId('employee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('job_title', 150)->nullable();
            $table->string('team', 150)->nullable();
            $table->date('start_date');
            $table->foreignId('supervisor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('welcome_message')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'start_date']);
        });

        Schema::create('plan_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_stage_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('instructions')->nullable();
            $table->string('resource_url', 500)->nullable();
            $table->string('kind', 20)->default('task');
            $table->string('responsible', 20)->default('employee');
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_date');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('location', 200)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->boolean('requires_confirmation')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('completion_note', 500)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['responsible_user_id', 'completed_at']);
            $table->index(['plan_id', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_tasks');
        Schema::dropIfExists('plan_stages');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('template_tasks');
        Schema::dropIfExists('template_stages');
        Schema::dropIfExists('templates');
        Schema::dropIfExists('settings');
    }
};
