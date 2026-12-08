<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property bool $demo Added by the example data of JSP-IT Business Suite (see App\Demo\SuiteDemo).
 * @property int $plan_id
 * @property string $name
 * @property string|null $description
 * @property int $position
 * @property-read Plan $plan
 * @property-read Collection<int, PlanTask> $tasks
 */
#[Fillable(['name', 'description', 'position'])]
class PlanStage extends Model
{
    protected function casts(): array
    {
        return ['demo' => 'boolean'];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Tasks in the order they are due.
     *
     * @return HasMany<PlanTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(PlanTask::class)->orderBy('due_date')->orderBy('scheduled_at')->orderBy('id');
    }
}
