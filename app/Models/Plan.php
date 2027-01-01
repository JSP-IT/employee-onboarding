<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PlanStatus;
use App\Onboarding\Progress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An onboarding plan of one employee: stages and tasks copied from templates and adjusted for the person.
 *
 * @property int $id
 * @property bool $demo Added by the example data of Business Suite (see App\Demo\SuiteDemo).
 * @property string $employee_name
 * @property int|null $employee_user_id
 * @property string|null $job_title
 * @property string|null $team
 * @property CarbonImmutable $start_date
 * @property int|null $supervisor_id
 * @property string|null $welcome_message
 * @property string|null $source_app The Business Suite app that has the person the plan was made for (see App\Newcomers\StaffNewcomers).
 * @property string|null $source_id The person's id in that app. One plan for each.
 * @property string|null $source_url The address of the person's page in that app (http or https).
 * @property PlanStatus $status
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $archived_at
 * @property int|null $created_by_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $employee
 * @property-read User|null $supervisor
 * @property-read User|null $createdBy
 * @property-read Collection<int, PlanStage> $stages
 * @property-read Collection<int, PlanTask> $tasks
 * @property-read Collection<int, PlanBooking> $bookings
 * @property-read Collection<int, PlanDocument> $documents
 */
#[Fillable(['employee_name', 'employee_user_id', 'job_title', 'team', 'start_date', 'supervisor_id', 'welcome_message'])]
class Plan extends Model
{
    protected function casts(): array
    {
        return [
            'demo' => 'boolean',
            'start_date' => DateOnly::class,
            'status' => PlanStatus::class,
            'completed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return HasMany<PlanStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(PlanStage::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<PlanTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(PlanTask::class);
    }

    /**
     * The desks and rooms booked from Office Booking for the newcomer's first days, by day.
     *
     * @return HasMany<PlanBooking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(PlanBooking::class)->orderBy('date')->orderBy('attempt');
    }

    /**
     * The newcomer's expiring documents added to Document Expiry Tracker, the ones that expire first first.
     *
     * @return HasMany<PlanDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(PlanDocument::class)->orderByRaw('expiry_on is null')->orderBy('expiry_on')->orderBy('id');
    }

    public function isArchived(): bool
    {
        return $this->status === PlanStatus::Archived;
    }

    public function progress(): Progress
    {
        return Progress::of($this->tasks);
    }

    /**
     * The plans a user may see: all for administrators, otherwise the plans they supervise and their own plan.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isAdmin()) {
            return;
        }
        $query->where(fn (Builder $q) => $q->where('supervisor_id', $user->id)->orWhere('employee_user_id', $user->id));
    }

    /** @param  Builder<Plan>  $query */
    public function scopeStatus(Builder $query, PlanStatus $status): void
    {
        $query->where('status', $status->value);
    }

    public function nextStagePosition(): int
    {
        return (int) $this->stages()->max('position') + 1;
    }
}
