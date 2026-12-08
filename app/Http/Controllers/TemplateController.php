<?php

namespace App\Http\Controllers;

use App\Models\Template;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Templates are managed by supervisors and administrators (the manage-templates gate on the routes). */
class TemplateController extends Controller
{
    public function index(): View
    {
        return view('templates.index', [
            'templates' => Template::query()->withCount(['stages', 'tasks'])->orderByDesc('is_active')->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        return view('templates.form', ['template' => new Template(['is_active' => true])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $template = new Template($this->validated($request));
        $template->created_by_id = $request->user()->id;
        $template->save();
        $template->stages()->create(['name' => __('templates.default_stage'), 'position' => 1]);

        return redirect()->route('templates.show', $template)->with('status', __('templates.created'));
    }

    public function show(Template $template): View
    {
        return view('templates.show', ['template' => $template->load('stages.tasks.responsibleUser')]);
    }

    public function edit(Template $template): View
    {
        return view('templates.form', ['template' => $template]);
    }

    public function update(Request $request, Template $template): RedirectResponse
    {
        $template->update($this->validated($request));

        return redirect()->route('templates.show', $template)->with('status', __('templates.updated'));
    }

    /** Plans keep their own copies of the tasks, so deleting a template never changes a plan. */
    public function destroy(Template $template): RedirectResponse
    {
        $template->delete();

        return redirect()->route('templates.index')->with('status', __('templates.deleted'));
    }

    public function duplicate(Request $request, Template $template): RedirectResponse
    {
        $copy = DB::transaction(function () use ($request, $template) {
            // A copy is the user's own, also of an example template.
            $copy = $template->replicate(['created_by_id', 'demo']);
            $copy->name = mb_substr(__('templates.copy_of', ['name' => $template->name]), 0, 150);
            $copy->created_by_id = $request->user()->id;
            $copy->save();
            foreach ($template->stages()->with('tasks')->get() as $stage) {
                $stageCopy = $copy->stages()->create($stage->only(['name', 'description', 'position']));
                foreach ($stage->tasks as $task) {
                    $stageCopy->tasks()->create($task->replicate(['template_stage_id', 'demo'])->getAttributes());
                }
            }

            return $copy;
        });

        return redirect()->route('templates.show', $copy)->with('status', __('templates.duplicated'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ]);
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
