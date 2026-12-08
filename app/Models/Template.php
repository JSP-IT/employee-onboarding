<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property int $id
 * @property bool $demo Added by the example data of JSP-IT Business Suite (see App\Demo\SuiteDemo).
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 * @property int|null $created_by_id
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, TemplateStage> $stages
 * @property-read Collection<int, TemplateTask> $tasks
 */
#[Fillable(['name', 'description', 'is_active'])]
class Template extends Model
{
    protected function casts(): array
    {
        return ['demo' => 'boolean', 'is_active' => 'boolean'];
    }

    /** @return HasMany<TemplateStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(TemplateStage::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasManyThrough<TemplateTask, TemplateStage, $this> */
    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(TemplateTask::class, TemplateStage::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @param  Builder<Template>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function nextStagePosition(): int
    {
        return (int) $this->stages()->max('position') + 1;
    }
}
