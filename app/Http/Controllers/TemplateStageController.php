<?php

namespace App\Http\Controllers;

use App\Models\Template;
use App\Models\TemplateStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TemplateStageController extends Controller
{
    public function store(Request $request, Template $template): RedirectResponse
    {
        $stage = $template->stages()->create($this->validated($request) + ['position' => $template->nextStagePosition()]);

        return redirect()->to(route('templates.show', $template).'#stage-'.$stage->id)->with('status', __('templates.stages.created'));
    }

    public function update(Request $request, TemplateStage $stage): RedirectResponse
    {
        $stage->update($this->validated($request));

        return redirect()->to(route('templates.show', $stage->template_id).'#stage-'.$stage->id)->with('status', __('templates.stages.updated'));
    }

    /** Deletes the stage and its tasks. */
    public function destroy(TemplateStage $stage): RedirectResponse
    {
        $stage->delete();

        return redirect()->route('templates.show', $stage->template_id)->with('status', __('templates.stages.deleted'));
    }

    /** Moves the stage one place up or down. */
    public function move(Request $request, TemplateStage $stage): RedirectResponse
    {
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];

        DB::transaction(function () use ($stage, $direction) {
            $stages = $stage->template->stages()->get()->values();
            $index = $stages->search(fn (TemplateStage $s) => $s->id === $stage->id);
            $swap = $direction === 'up' ? $index - 1 : $index + 1;
            if ($index === false || ! isset($stages[$swap])) {
                return;
            }
            $ordered = $stages->all();
            [$ordered[$index], $ordered[$swap]] = [$ordered[$swap], $ordered[$index]];
            foreach ($ordered as $position => $s) {
                $s->update(['position' => $position + 1]);
            }
        });

        return redirect()->to(route('templates.show', $stage->template_id).'#stage-'.$stage->id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:1000']]);
    }
}
