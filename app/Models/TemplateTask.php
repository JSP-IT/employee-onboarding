<?php

namespace App\Models;

use App\Enums\Responsible;
use App\Enums\TaskKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property bool $demo Added by the example data of JSP-IT Business Suite (see App\Demo\SuiteDemo).
 * @property int $template_stage_id
 * @property string $title
 * @property string|null $instructions
 * @property string|null $resource_url
 * @property TaskKind $kind
 * @property Responsible $responsible
 * @property int|null $responsible_user_id
 * @property int $due_offset Working days from the start date; negative before the start.
 * @property int|null $duration_minutes
 * @property bool $requires_confirmation
 * @property-read TemplateStage $stage
 * @property-read User|null $responsibleUser
 */
#[Fillable(['title', 'instructions', 'resource_url', 'kind', 'responsible', 'responsible_user_id', 'due_offset', 'duration_minutes', 'requires_confirmation'])]
class TemplateTask extends Model
{
    protected function casts(): array
    {
        return [
            'demo' => 'boolean',
            'kind' => TaskKind::class,
            'responsible' => Responsible::class,
            'due_offset' => 'integer',
            'duration_minutes' => 'integer',
            'requires_confirmation' => 'boolean',
        ];
    }

    /** @return BelongsTo<TemplateStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(TemplateStage::class, 'template_stage_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }
}
