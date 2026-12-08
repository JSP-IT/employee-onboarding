@use('App\Onboarding\WorkingDays')
<x-app-layout :title="$template->name">
    <x-page-header :title="$template->name" :subtitle="$template->description">
        <x-slot:actions>
            @unless ($template->is_active)
                <span class="badge status-archived">{{ __('templates.inactive') }}</span>
            @endunless
            <a href="{{ route('templates.edit', $template) }}" class="btn btn-secondary">{{ __('app.edit') }}</a>
            <form method="POST" action="{{ route('templates.duplicate', $template) }}">
                @csrf
                <button type="submit" class="btn btn-secondary">{{ __('templates.duplicate') }}</button>
            </form>
            <form method="POST" action="{{ route('templates.destroy', $template) }}" data-confirm="{{ __('templates.delete_confirm') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">{{ __('app.delete') }}</button>
            </form>
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-6">
        @foreach ($template->stages as $stage)
            <section id="stage-{{ $stage->id }}" class="card" aria-labelledby="tstage-{{ $stage->id }}-heading">
                <div class="flex flex-wrap items-start justify-between gap-3 px-5 py-4">
                    <div>
                        <h2 id="tstage-{{ $stage->id }}-heading">{{ $stage->name }}</h2>
                        @if ($stage->description)
                            <p class="text-sm text-slate-600">{{ $stage->description }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @foreach (['up' => ['↑', __('templates.stages.move_up'), ! $loop->first], 'down' => ['↓', __('templates.stages.move_down'), ! $loop->last]] as $direction => [$arrow, $label, $enabled])
                            @if ($enabled)
                                <form method="POST" action="{{ route('template-stages.move', $stage) }}">
                                    @csrf
                                    <input type="hidden" name="direction" value="{{ $direction }}">
                                    <button type="submit" class="btn btn-secondary btn-sm" title="{{ $label }}"><span aria-hidden="true">{{ $arrow }}</span><span class="sr-only">{{ $label }}: {{ $stage->name }}</span></button>
                                </form>
                            @endif
                        @endforeach
                        <a href="{{ route('templates.tasks.create', [$template, 'stage' => $stage->id]) }}" class="btn btn-secondary btn-sm">+ {{ __('templates.tasks.add') }}</a>
                        <details class="relative">
                            <summary class="btn btn-secondary btn-sm cursor-pointer list-none">⋯ <span class="sr-only">{{ __('templates.stages.rename') }}: {{ $stage->name }}</span></summary>
                            <div class="absolute right-0 z-10 mt-2 w-80 space-y-3 rounded-lg border border-slate-200 bg-surface p-3 shadow-lg">
                                <form method="POST" action="{{ route('template-stages.update', $stage) }}" class="space-y-2">
                                    @csrf
                                    @method('PUT')
                                    <x-field name="name" :id="'tstage-name-'.$stage->id" :label="__('templates.stages.name')" :value="$stage->name" required maxlength="150" />
                                    <x-field name="description" :id="'tstage-desc-'.$stage->id" type="textarea" rows="2" :label="__('templates.stages.description')" :value="$stage->description" maxlength="1000" />
                                    <button type="submit" class="btn btn-secondary btn-sm">{{ __('app.save') }}</button>
                                </form>
                                <form method="POST" action="{{ route('template-stages.destroy', $stage) }}" data-confirm="{{ __('templates.stages.delete_confirm') }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm">{{ __('app.delete') }}</button>
                                </form>
                            </div>
                        </details>
                    </div>
                </div>
                @if ($stage->tasks->isEmpty())
                    <p class="border-t border-slate-100 px-5 py-4 text-sm text-slate-600">{{ __('templates.stages.empty') }}</p>
                @else
                    <div class="overflow-x-auto border-t border-slate-100">
                        <table class="table min-w-[44rem] table-fixed">
                            <thead>
                                <tr>
                                    <th scope="col" class="w-56">{{ __('templates.columns.when') }}</th>
                                    <th scope="col">{{ __('templates.columns.task') }}</th>
                                    <th scope="col" class="w-48">{{ __('templates.columns.responsible') }}</th>
                                    <th scope="col" class="w-20"><span class="sr-only">{{ __('app.edit') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($stage->tasks as $task)
                                    <tr id="task-{{ $task->id }}">
                                        <td class="whitespace-nowrap">{{ WorkingDays::describe($task->due_offset) }}</td>
                                        <td>
                                            <span class="font-medium">{{ $task->title }}</span>
                                            <span class="mt-1 flex flex-wrap gap-1.5">
                                                @if ($task->kind->isScheduled())
                                                    <span class="badge kind-badge">{{ $task->kind->label() }}@if ($task->duration_minutes) · {{ __('plans.tasks.duration_value', ['minutes' => $task->duration_minutes]) }}@endif</span>
                                                @endif
                                                @if ($task->requires_confirmation)
                                                    <span class="badge task-awaiting-confirmation"><span aria-hidden="true">◐</span> {{ __('templates.confirmation_short') }}</span>
                                                @endif
                                                @if ($task->resource_url)
                                                    <a href="{{ $task->resource_url }}" target="_blank" rel="noopener noreferrer" class="text-xs">{{ __('plans.tasks.resource') }} <span class="sr-only">{{ __('app.opens_new_tab') }}</span><span aria-hidden="true">↗</span></a>
                                                @endif
                                            </span>
                                            @if ($task->instructions)
                                                <p class="mt-1 text-xs text-slate-600">{{ Str::limit($task->instructions, 160) }}</p>
                                            @endif
                                        </td>
                                        <td>{{ $task->responsible === App\Enums\Responsible::User ? ($task->responsibleUser->name ?? __('plans.removed_user')) : $task->responsible->label() }}</td>
                                        <td><a href="{{ route('template-tasks.edit', $task) }}" class="btn btn-secondary btn-sm">{{ __('app.edit') }}<span class="sr-only">: {{ $task->title }}</span></a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endforeach

        <form method="POST" action="{{ route('templates.stages.store', $template) }}" class="card card-body max-w-xl space-y-3">
            @csrf
            <h2>{{ __('templates.stages.add') }}</h2>
            <x-field name="name" id="new-stage-name" :label="__('templates.stages.name')" required maxlength="150" />
            <x-field name="description" id="new-stage-description" type="textarea" rows="2" :label="__('templates.stages.description')" maxlength="1000" />
            <button type="submit" class="btn btn-secondary">{{ __('templates.stages.add') }}</button>
        </form>
    </div>
</x-app-layout>
