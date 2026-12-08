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
 * @property int $template_id
 * @property string $name
 * @property string|null $description
 * @property int $position
 * @property-read Template $template
 * @property-read Collection<int, TemplateTask> $tasks
 */
#[Fillable(['name', 'description', 'position'])]
class TemplateStage extends Model
{
    protected function casts(): array
    {
        return ['demo' => 'boolean'];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /**
     * Tasks in the order they are due.
     *
     * @return HasMany<TemplateTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(TemplateTask::class)->orderBy('due_offset')->orderBy('id');
    }
}
