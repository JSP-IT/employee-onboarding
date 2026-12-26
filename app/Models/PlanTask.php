<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Support\SuiteApps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property bool $demo Added by the example data of JSP-IT Business Suite (see App\Demo\SuiteDemo).
 * @property int $plan_id
 * @property int $plan_stage_id
 * @property string $title
 * @property string|null $instructions
 * @property string|null $resource_url
 * @property TaskKind $kind
 * @property Responsible $responsible
 * @property int|null $responsible_user_id
 * @property CarbonImmutable $due_date
 * @property CarbonImmutable|null $scheduled_at
 * @property string|null $location
 * @property int|null $duration_minutes
 * @property bool $requires_confirmation
 * @property CarbonImmutable|null $completed_at
 * @property int|null $completed_by_id
 * @property string|null $completion_note
 * @property CarbonImmutable|null $confirmed_at
 * @property int|null $confirmed_by_id
 * @property string|null $source_app The JSP-IT Business Suite app the task was sent from (POST /api/suite/tasks).
 * @property string|null $source_title The title of the item in that app, e.g. a meeting.
 * @property string|null $source_url The address of the item in that app (http or https).
 * @property string|null $idempotency_key The caller's Idempotency-Key, unique per person.
 * @property int|null $idempotency_user_id The person who sent the task with the key.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Plan $plan
 * @property-read PlanStage $stage
 * @property-read User|null $responsibleUser
 * @property-read User|null $completedBy
 * @property-read User|null $confirmedBy
 */
#[Fillable(['plan_stage_id', 'title', 'instructions', 'resource_url', 'kind', 'responsible', 'responsible_user_id', 'due_date', 'scheduled_at', 'location', 'duration_minutes', 'requires_confirmation'])]
class PlanTask extends Model
{
    protected function casts(): array
    {
        return [
            'demo' => 'boolean',
            'kind' => TaskKind::class,
            'responsible' => Responsible::class,
            'due_date' => DateOnly::class,
            'scheduled_at' => 'immutable_datetime',
            'duration_minutes' => 'integer',
            'requires_confirmation' => 'boolean',
            'completed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<PlanStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(PlanStage::class, 'plan_stage_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_id');
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function needsConfirmation(): bool
    {
        return $this->requires_confirmation && $this->completed_at !== null && $this->confirmed_at === null;
    }

    /** Done, and confirmed by the employee when the task asks for it. */
    public function isFinished(): bool
    {
        return $this->completed_at !== null && (! $this->requires_confirmation || $this->confirmed_at !== null);
    }

    /**
     * Where the task was sent from, e.g. "From Meeting Minutes: Weekly meeting 7.12.2026", or null for a task added in
     * Employee Onboarding. The link is source_url.
     */
    public function sourceText(): ?string
    {
        if ($this->source_app === null) {
            return null;
        }
        $app = SuiteApps::name($this->source_app);

        return $this->source_title === null || $this->source_title === ''
            ? __('plans.tasks.source', ['app' => $app])
            : __('plans.tasks.source_title', ['app' => $app, 'title' => $this->source_title]);
    }

    /** The id of the user responsible for the task, following the plan's employee and supervisor. */
    public function responsibleUserId(): ?int
    {
        return match ($this->responsible) {
            Responsible::Employee => $this->plan->employee_user_id,
            Responsible::Supervisor => $this->plan->supervisor_id,
            Responsible::User => $this->responsible_user_id,
        };
    }

    /** The name shown as the task owner. */
    public function responsibleName(?string $locale = null): string
    {
        return match ($this->responsible) {
            Responsible::Employee => $this->plan->employee_name,
            Responsible::Supervisor => $this->plan->supervisor->name ?? __('plans.no_supervisor', [], $locale),
            Responsible::User => $this->responsibleUser->name ?? __('plans.removed_user', [], $locale),
        };
    }

    public function status(?CarbonImmutable $today = null, ?int $dueSoonDays = null): TaskStatus
    {
        if ($this->completed_at !== null) {
            return $this->needsConfirmation() ? TaskStatus::AwaitingConfirmation : TaskStatus::Done;
        }
        $today ??= CarbonImmutable::today();
        $dueSoonDays ??= Setting::current()->due_soon_days;

        return match (true) {
            $this->due_date->lt($today) => TaskStatus::Overdue,
            $this->due_date->lte($today->addDays($dueSoonDays)) => TaskStatus::DueSoon,
            default => TaskStatus::Open,
        };
    }

    /**
     * Open tasks a user is responsible for in active plans, directly or as the plan's employee or supervisor.
     *
     * @param  Builder<PlanTask>  $query
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->whereHas('plan', fn (Builder $plan) => $plan->where('status', 'active'))
            ->where(function (Builder $q) use ($user) {
                $q->where(fn (Builder $direct) => $direct->where('responsible', Responsible::User->value)->where('responsible_user_id', $user->id))
                    ->orWhere(fn (Builder $employee) => $employee->where('responsible', Responsible::Employee->value)
                        ->whereHas('plan', fn (Builder $plan) => $plan->where('employee_user_id', $user->id)))
                    ->orWhere(fn (Builder $supervisor) => $supervisor->where('responsible', Responsible::Supervisor->value)
                        ->whereHas('plan', fn (Builder $plan) => $plan->where('supervisor_id', $user->id)));
            });
    }

    /**
     * The tasks of the active plans on the supervisor dashboard of the user, whoever is responsible for them. None for an
     * employee, who has no such dashboard.
     *
     * @param  Builder<PlanTask>  $query
     */
    public function scopeFollowedBy(Builder $query, User $user): void
    {
        $query->whereHas('plan', fn (Builder $plan) => $plan->visibleTo($user)->where('status', PlanStatus::Active->value))
            ->when(! $user->canSupervise(), fn (Builder $q) => $q->whereRaw('1 = 0'));
    }

    /**
     * Done tasks that wait for the user's confirmation, as PlanTaskPolicy::confirm() allows it: the employee's own, and for
     * an employee without an account the plan's supervisor's. An administrator may record any of the latter, but only the
     * supervisor is waited for.
     *
     * @param  Builder<PlanTask>  $query
     */
    public function scopeToBeConfirmedBy(Builder $query, User $user): void
    {
        $query->whereNotNull('completed_at')->where('requires_confirmation', true)->whereNull('confirmed_at')
            ->whereHas('plan', fn (Builder $plan) => $plan->where('status', '!=', PlanStatus::Archived->value)
                ->where(fn (Builder $q) => $q->where('employee_user_id', $user->id)
                    ->when($user->canSupervise(), fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('employee_user_id')->where('supervisor_id', $user->id)))));
    }
}
