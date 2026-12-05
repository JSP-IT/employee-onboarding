<?php

namespace App\Http\Controllers;

use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Template;
use App\Models\TemplateTask;
use App\Models\User;
use App\Onboarding\WorkingDays;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TemplateTaskController extends Controller
{
    public function create(Request $request, Template $template): View
    {
        $task = new TemplateTask([
            'kind' => TaskKind::Task,
            'responsible' => Responsible::Employee,
            'due_offset' => 0,
        ]);
        $task->template_stage_id = $request->integer('stage') ?: (int) $template->stages()->value('id');

        return view('templates.task-form', ['template' => $template, 'task' => $task] + $this->options($template));
    }

    public function store(Request $request, Template $template): RedirectResponse
    {
        $data = $this->validated($request, $template);
        $task = new TemplateTask(Arr::except($data, 'template_stage_id'));
        $task->template_stage_id = $data['template_stage_id'];
        $task->save();
        $template->touch();

        return redirect()->to(route('templates.show', $template).'#task-'.$task->id)->with('status', __('templates.tasks.created'));
    }

    public function edit(TemplateTask $task): View
    {
        $template = $task->stage->template;

        return view('templates.task-form', ['template' => $template, 'task' => $task] + $this->options($template));
    }

    public function update(Request $request, TemplateTask $task): RedirectResponse
    {
        $template = $task->stage->template;
        $data = $this->validated($request, $template);
        $task->fill(Arr::except($data, 'template_stage_id'));
        $task->template_stage_id = $data['template_stage_id'];
        $task->save();
        $template->touch();

        return redirect()->to(route('templates.show', $template).'#task-'.$task->id)->with('status', __('templates.tasks.updated'));
    }

    public function destroy(TemplateTask $task): RedirectResponse
    {
        $templateId = $task->stage->template_id;
        $task->delete();

        return redirect()->route('templates.show', $templateId)->with('status', __('templates.tasks.deleted'));
    }

    /** @return array<string, mixed> */
    private function options(Template $template): array
    {
        return [
            'stages' => $template->stages()->pluck('name', 'id'),
            'users' => User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Template $template): array
    {
        $data = $request->validate([
            'template_stage_id' => ['required', 'integer', Rule::exists('template_stages', 'id')->where('template_id', $template->id)],
            'title' => ['required', 'string', 'max:200'],
            'kind' => ['required', Rule::enum(TaskKind::class)],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'resource_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'responsible' => ['required', Rule::enum(Responsible::class)],
            'responsible_user_id' => ['nullable', 'required_if:responsible,user', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'due_offset' => ['required', 'integer', 'min:'.WorkingDays::MIN_OFFSET, 'max:'.WorkingDays::MAX_OFFSET],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'requires_confirmation' => ['boolean'],
        ]);
        $data['requires_confirmation'] = $request->boolean('requires_confirmation');
        if ($data['responsible'] !== Responsible::User->value) {
            $data['responsible_user_id'] = null;
        }
        if ($data['kind'] === TaskKind::Task->value) {
            $data['duration_minutes'] = null;
        }

        return $data;
    }
}
