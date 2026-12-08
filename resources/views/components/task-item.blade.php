@use('App\Support\Format')
@props(['task', 'today', 'dueSoonDays', 'return' => null, 'showPlan' => false])
@php
    $status = $task->status($today, $dueSoonDays);
    $itemClass = match ($status) {
        \App\Enums\TaskStatus::Overdue => 'task-item-overdue',
        \App\Enums\TaskStatus::DueSoon => 'task-item-due-soon',
        \App\Enums\TaskStatus::AwaitingConfirmation => 'task-item-awaiting-confirmation',
        \App\Enums\TaskStatus::Done => 'task-item-done',
        default => '',
    };
@endphp
{{-- The layout follows the width of the list (a container query), so items in a narrow sidebar stack like on a phone. --}}
<li id="task-{{ $task->id }}" class="task-item {{ $itemClass }}">
    <div class="task-item-body">
        <div class="min-w-0 flex-1 space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <x-task-status :status="$status" />
                @if ($task->kind->isScheduled())
                    <span class="badge kind-badge">{{ $task->kind->label() }}</span>
                @endif
            </div>
            <p class="font-medium text-slate-900">{{ $task->title }}</p>
            @if ($task->source_app)
                <p class="text-sm text-slate-600" data-task-source>
                    @if ($task->source_url)
                        <a href="{{ $task->source_url }}" target="_blank" rel="noopener noreferrer">{{ $task->sourceText() }} <span class="sr-only">{{ __('app.opens_new_tab') }}</span><span aria-hidden="true">↗</span></a>
                    @else
                        {{ $task->sourceText() }}
                    @endif
                </p>
            @endif
            @if ($showPlan)
                <p class="text-sm text-slate-600">
                    @can('view', $task->plan)
                        <a href="{{ route('plans.show', $task->plan) }}#task-{{ $task->id }}">{{ __('plans.my_tasks.for', ['name' => $task->plan->employee_name]) }}</a>
                    @else
                        {{ __('plans.my_tasks.for', ['name' => $task->plan->employee_name]) }}
                    @endcan
                </p>
            @endif
            <p class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600">
                <span><span class="sr-only">{{ __('plans.tasks.responsible') }}: </span><span aria-hidden="true">👤</span> {{ $task->responsibleName() }}</span>
                <span><time datetime="{{ Format::iso($task->due_date) }}">{{ __('plans.tasks.due', ['date' => Format::date($task->due_date)]) }}</time></span>
                @if ($task->scheduled_at)
                    <span><span class="sr-only">{{ __('plans.tasks.scheduled_at') }}: </span><span aria-hidden="true">🗓</span> {{ Format::dateTime($task->scheduled_at) }}</span>
                @endif
                @if ($task->location)
                    <span><span class="sr-only">{{ __('plans.tasks.location') }}: </span><span aria-hidden="true">📍</span> {{ $task->location }}</span>
                @endif
                @if ($task->duration_minutes)
                    <span>{{ __('plans.tasks.duration_value', ['minutes' => $task->duration_minutes]) }}</span>
                @endif
            </p>
            @if ($task->instructions)
                <details class="text-sm">
                    <summary class="cursor-pointer font-medium text-brand-700">{{ __('plans.tasks.show_instructions') }}</summary>
                    <p class="prose-text mt-1">{{ $task->instructions }}</p>
                </details>
            @endif
            @if ($task->resource_url)
                <p class="text-sm"><a href="{{ $task->resource_url }}" target="_blank" rel="noopener noreferrer">{{ __('plans.tasks.resource') }} <span class="sr-only">{{ __('app.opens_new_tab') }}</span><span aria-hidden="true">↗</span></a></p>
            @endif
            @if ($task->completed_at)
                <p class="text-sm text-slate-700">{{ __('plans.tasks.done_by', ['date' => Format::date($task->completed_at), 'name' => $task->completedBy->name ?? __('plans.removed_user')]) }}</p>
                @if ($task->completion_note)
                    <p class="prose-text">“{{ $task->completion_note }}”</p>
                @endif
                @if ($task->requires_confirmation)
                    @if ($task->confirmed_at)
                        <p class="text-sm text-slate-700">{{ __('plans.tasks.confirmed_by', ['date' => Format::date($task->confirmed_at), 'name' => $task->confirmedBy->name ?? __('plans.removed_user')]) }}</p>
                    @else
                        <p class="text-sm font-medium text-violet-900">{{ __('plans.tasks.waiting_confirmation') }}</p>
                    @endif
                @endif
            @endif
        </div>
        <div class="flex shrink-0 flex-wrap items-start gap-2 @2xl:max-w-xs @2xl:justify-end">
            @can('complete', $task)
                <form method="POST" action="{{ route('tasks.complete', $task) }}">
                    @csrf
                    @if ($return) <input type="hidden" name="return" value="{{ $return }}"> @endif
                    <button type="submit" class="btn btn-primary">✓ {{ __('plans.tasks.complete') }}</button>
                </form>
                <details class="w-full text-sm @2xl:w-auto">
                    <summary class="cursor-pointer py-2 text-brand-700">{{ __('plans.tasks.complete_with_note') }}</summary>
                    <form method="POST" action="{{ route('tasks.complete', $task) }}" class="mt-2 space-y-2">
                        @csrf
                        @if ($return) <input type="hidden" name="return" value="{{ $return }}"> @endif
                        <x-field name="completion_note" :id="'note-'.$task->id" type="textarea" rows="2" maxlength="500" :label="__('plans.tasks.note')" :hint="__('plans.tasks.note_hint')" />
                        <button type="submit" class="btn btn-secondary btn-sm">{{ __('plans.tasks.complete') }}</button>
                    </form>
                </details>
            @endcan
            @can('confirm', $task)
                <form method="POST" action="{{ route('tasks.confirm', $task) }}" class="w-full space-y-2 rounded-lg border border-violet-200 bg-violet-50 p-3 @2xl:w-64">
                    @csrf
                    @if ($return) <input type="hidden" name="return" value="{{ $return }}"> @endif
                    <p class="text-sm text-violet-950">{{ $task->plan->employee_user_id ? __('plans.tasks.confirm_text') : __('plans.tasks.confirm_on_behalf') }}</p>
                    <button type="submit" class="btn btn-primary btn-sm">{{ __('plans.tasks.confirm') }}</button>
                </form>
            @endcan
            @can('reopen', $task)
                <form method="POST" action="{{ route('tasks.reopen', $task) }}" data-confirm="{{ __('plans.tasks.reopen_confirm') }}">
                    @csrf
                    @if ($return) <input type="hidden" name="return" value="{{ $return }}"> @endif
                    <button type="submit" class="btn btn-secondary btn-sm">{{ __('plans.tasks.reopen') }}</button>
                </form>
            @endcan
            @if (! $return)
                @can('update', $task)
                    <a href="{{ route('tasks.edit', $task) }}" class="btn btn-secondary btn-sm">{{ __('app.edit') }}<span class="sr-only">: {{ $task->title }}</span></a>
                @endcan
            @endif
        </div>
    </div>
</li>
