@use('App\Support\Format')
@use('App\Support\SuiteApps')
<x-app-layout :title="$plan->employee_name">
    <div class="mb-6 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-slate-600">
                    @can('viewAny', App\Models\Plan::class)
                        <a href="{{ route('plans.index') }}">{{ __('app.nav.plans') }}</a> /
                    @endcan
                </p>
                <h1 class="flex flex-wrap items-center gap-3">{{ $plan->employee_name }} <x-plan-status :status="$plan->status" /></h1>
                <p class="mt-1 text-sm text-slate-600">{{ collect([$plan->job_title, $plan->team])->filter()->implode(' · ') }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('plans.report', $plan) }}" class="btn btn-secondary">⤓ {{ __('plans.actions.report') }}</a>
                @can('update', $plan)
                    <a href="{{ route('plans.edit', $plan) }}" class="btn btn-secondary">{{ __('plans.actions.edit') }}</a>
                @endcan
                @can('archive', $plan)
                    <form method="POST" action="{{ route('plans.archive', $plan) }}" data-confirm="{{ $progress->isComplete() ? __('plans.actions.archive_confirm') : __('plans.actions.archive_incomplete_confirm') }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary">{{ __('plans.actions.archive') }}</button>
                    </form>
                @endcan
                @can('restore', $plan)
                    <form method="POST" action="{{ route('plans.restore', $plan) }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary">{{ __('plans.actions.restore') }}</button>
                    </form>
                @endcan
            </div>
        </div>

        <div class="card card-body grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <dl class="dl-grid">
                <dt>{{ __('plans.fields.start_date') }}</dt>
                <dd><time datetime="{{ Format::iso($plan->start_date) }}">{{ Format::date($plan->start_date) }}</time></dd>
                <dt>{{ __('plans.fields.supervisor') }}</dt>
                <dd>{{ $plan->supervisor->name ?? __('plans.no_supervisor') }}</dd>
                <dt>{{ __('plans.fields.employee_user_id') }}</dt>
                <dd>{{ $plan->employee?->email ?? __('plans.fields.no_account') }}</dd>
                @if ($plan->source_id !== null)
                    <dt>{{ __('newcomers.person') }}</dt>
                    <dd>
                        @if ($plan->source_url !== null && auth()->user()->can('manages', $plan))
                            <a href="{{ $plan->source_url }}" target="_blank" rel="noopener noreferrer">{{ SuiteApps::name((string) $plan->source_app) }} <span aria-hidden="true">↗</span><span class="sr-only"> ({{ __('workspace.new_tab') }})</span></a>
                        @else
                            {{ SuiteApps::name((string) $plan->source_app) }}
                        @endif
                    </dd>
                @endif
                @if ($plan->completed_at)
                    <dt>{{ __('plans.fields.status') }}</dt>
                    <dd>{{ __('plans.completed_on', ['date' => Format::date($plan->completed_at)]) }}@if ($plan->archived_at) · {{ __('plans.archived_on', ['date' => Format::date($plan->archived_at)]) }}@endif</dd>
                @elseif ($plan->archived_at)
                    <dt>{{ __('plans.fields.status') }}</dt>
                    <dd>{{ __('plans.archived_on', ['date' => Format::date($plan->archived_at)]) }}</dd>
                @endif
            </dl>
            <div>
                <h2 class="mb-2 text-sm font-semibold text-slate-700">{{ __('plans.fields.progress') }}</h2>
                <x-progress-bar :progress="$progress" large />
                <p class="mt-2 text-sm text-slate-700">{{ __('plans.progress_label', ['finished' => $progress->finished, 'total' => $progress->total]) }}</p>
                <p class="mt-1 flex flex-wrap gap-2">
                    @if ($progress->overdue > 0)
                        <span class="badge task-overdue"><span aria-hidden="true">!</span> {{ __('plans.overdue_count', ['count' => $progress->overdue]) }}</span>
                    @endif
                    @if ($progress->awaitingConfirmation > 0)
                        <span class="badge task-awaiting-confirmation"><span aria-hidden="true">◐</span> {{ __('plans.awaiting_count', ['count' => $progress->awaitingConfirmation]) }}</span>
                    @endif
                </p>
            </div>
        </div>

        @if ($plan->isArchived())
            <p class="alert alert-warning">{{ __('plans.archived_notice') }}</p>
        @elseif ($progress->isComplete())
            <p class="alert alert-success">{{ __('plans.completed_notice') }}</p>
        @endif

        @if ($plan->welcome_message)
            <figure class="rounded-xl bg-brand-50 p-5">
                <blockquote class="prose-text text-slate-800">{{ $plan->welcome_message }}</blockquote>
                @if ($plan->supervisor)
                    <figcaption class="mt-2 text-sm font-medium text-brand-900">— {{ __('dashboard.employee.message_from', ['name' => $plan->supervisor->name]) }}</figcaption>
                @endif
            </figure>
        @endif
    </div>

    <div class="space-y-6">
        @foreach ($plan->stages as $stage)
            @php
                $finished = $stage->tasks->filter(fn ($t) => $t->isFinished())->count();
            @endphp
            <section id="stage-{{ $stage->id }}" class="card" aria-labelledby="stage-{{ $stage->id }}-heading">
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-5">
                    <div>
                        <h2 id="stage-{{ $stage->id }}-heading">{{ $stage->name }}</h2>
                        @if ($stage->description)
                            <p class="text-sm text-slate-600">{{ $stage->description }}</p>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge {{ $stage->tasks->isNotEmpty() && $finished === $stage->tasks->count() ? 'task-done' : 'task-open' }}">
                            <span class="sr-only">{{ __('plans.fields.progress') }}:</span> {{ __('plans.stage_progress', ['finished' => $finished, 'total' => $stage->tasks->count()]) }}
                        </span>
                        @can('update', $plan)
                            <a href="{{ route('plans.tasks.create', [$plan, 'stage' => $stage->id]) }}" class="btn btn-secondary btn-sm">+ {{ __('plans.actions.add_task') }}</a>
                            <details class="relative">
                                <summary class="btn btn-secondary btn-sm cursor-pointer list-none">⋯ <span class="sr-only">{{ __('plans.stages.rename') }}: {{ $stage->name }}</span></summary>
                                <div class="absolute right-0 z-10 mt-2 w-72 space-y-3 rounded-lg border border-slate-200 bg-surface p-3 shadow-lg">
                                    <form method="POST" action="{{ route('plan-stages.update', $stage) }}" class="space-y-2">
                                        @csrf
                                        @method('PUT')
                                        <x-field name="name" :id="'stage-name-'.$stage->id" :label="__('plans.stages.name')" :value="$stage->name" required maxlength="150" />
                                        <button type="submit" class="btn btn-secondary btn-sm">{{ __('app.save') }}</button>
                                    </form>
                                    @if ($stage->tasks->isEmpty())
                                        <form method="POST" action="{{ route('plan-stages.destroy', $stage) }}" data-confirm="{{ __('plans.stages.delete_confirm') }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-danger btn-sm">{{ __('app.delete') }}</button>
                                        </form>
                                    @endif
                                </div>
                            </details>
                        @endcan
                    </div>
                </div>
                @if ($stage->tasks->isEmpty())
                    <p class="border-t border-slate-100 px-5 py-4 text-sm text-slate-600">{{ __('plans.stage_empty') }}</p>
                @else
                    <ul>
                        @foreach ($stage->tasks as $task)
                            <x-task-item :task="$task" :today="$today" :due-soon-days="$dueSoonDays" />
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach

        @if ($workspace !== null)
            @include('plans.workspace')
        @endif

        @if ($canAddDocuments || $plan->documents->isNotEmpty())
            @include('plans.documents')
        @endif

        @can('update', $plan)
            <div class="grid gap-6 md:grid-cols-2">
                <form method="POST" action="{{ route('plans.stages.store', $plan) }}" class="card card-body space-y-3">
                    @csrf
                    <h2>{{ __('plans.actions.add_stage') }}</h2>
                    <x-field name="name" id="new-stage-name" :label="__('plans.stages.name')" required maxlength="150" />
                    <button type="submit" class="btn btn-secondary">{{ __('plans.actions.add') }}</button>
                </form>
                @if ($templates->isNotEmpty())
                    <form method="POST" action="{{ route('plans.add-template', $plan) }}" class="card card-body space-y-3">
                        @csrf
                        <h2>{{ __('plans.actions.add_template') }}</h2>
                        <x-select name="template_id" :label="__('plans.fields.templates')" :options="$templates->all()" required />
                        <button type="submit" class="btn btn-secondary">{{ __('plans.actions.add') }}</button>
                    </form>
                @endif
            </div>
        @endcan

        @can('export', $plan)
            <section class="card card-body space-y-3" aria-labelledby="personal-data-heading">
                <h2 id="personal-data-heading">{{ __('plans.personal_data') }}</h2>
                <p class="text-sm text-slate-600">{{ __('plans.personal_data_text') }}</p>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('plans.data', $plan) }}" class="btn btn-secondary">⤓ {{ __('plans.actions.export') }}</a>
                    @can('delete', $plan)
                        <form method="POST" action="{{ route('plans.destroy', $plan) }}" data-confirm="{{ __('plans.actions.delete_confirm') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger">{{ __('plans.actions.delete') }}</button>
                        </form>
                    @endcan
                </div>
            </section>
        @endcan
    </div>
</x-app-layout>
