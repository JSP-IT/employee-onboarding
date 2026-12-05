@php
    $editing = $task->exists;
    $kinds = collect(App\Enums\TaskKind::cases())->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all();
    $responsibles = collect(App\Enums\Responsible::cases())->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all();
@endphp
<x-app-layout :title="$editing ? __('templates.tasks.edit_title') : __('templates.tasks.new_title')">
    <x-page-header :title="$editing ? __('templates.tasks.edit_title') : __('templates.tasks.new_title')" :subtitle="$template->name" />
    <form method="POST" action="{{ $editing ? route('template-tasks.update', $task) : route('templates.tasks.store', $template) }}" class="card card-body max-w-3xl space-y-4" novalidate>
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="title" :label="__('plans.tasks.title')" :value="$task->title" required maxlength="200" class="sm:col-span-2" />
            <x-select name="template_stage_id" :label="__('plans.tasks.stage')" :value="$task->template_stage_id" :options="$stages->all()" required />
            <x-select name="kind" :label="__('plans.tasks.kind')" :value="$task->kind" :options="$kinds" required />
            <x-select name="responsible" :label="__('plans.tasks.responsible')" :value="$task->responsible" :options="$responsibles" required />
            <div data-show-when="responsible" data-show-values="user">
                <x-select name="responsible_user_id" :label="__('plans.tasks.responsible_user')" :value="$task->responsible_user_id" :options="$users->all()" :placeholder="'–'" />
            </div>
            <x-field name="due_offset" type="number" min="-60" max="260" :label="__('templates.tasks.due_offset')" :value="$task->due_offset" required
                     :hint="__('templates.tasks.due_offset_hint')" class="sm:col-span-2" />
            <div data-show-when="kind" data-show-values="training session">
                <x-field name="duration_minutes" type="number" min="1" max="1440" :label="__('templates.tasks.duration')" :value="$task->duration_minutes" />
            </div>
        </div>
        <x-field name="instructions" type="textarea" rows="5" :label="__('plans.tasks.instructions')" :value="$task->instructions" maxlength="5000" :hint="__('plans.tasks.instructions_hint')" />
        <x-field name="resource_url" type="url" :label="__('plans.tasks.resource_url')" :value="$task->resource_url" maxlength="500" :hint="__('plans.tasks.resource_hint')" />
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" name="requires_confirmation" value="1" class="mt-0.5 h-4 w-4" @checked(old('requires_confirmation', $task->requires_confirmation))>
            <span><span class="font-medium">{{ __('plans.tasks.requires_confirmation') }}</span><br><span class="text-slate-600">{{ __('plans.tasks.requires_confirmation_hint') }}</span></span>
        </label>
        <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
            <a href="{{ route('templates.show', $template) }}" class="btn btn-secondary">{{ __('app.cancel') }}</a>
        </div>
    </form>
    @if ($editing)
        <form method="POST" action="{{ route('template-tasks.destroy', $task) }}" class="mt-4" data-confirm="{{ __('templates.tasks.delete_confirm') }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger">{{ __('app.delete') }}</button>
        </form>
    @endif
</x-app-layout>
