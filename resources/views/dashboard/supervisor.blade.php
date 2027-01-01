@use('App\Oidc\Settings')
@use('App\Support\Format')
<x-app-layout :title="__('dashboard.title')">
    <x-page-header :title="__('dashboard.title')" :subtitle="__('dashboard.subtitle', ['date' => Format::date($today)])">
        <x-slot:actions>
            <a href="{{ route('plans.create') }}" class="btn btn-primary">+ {{ __('plans.new') }}</a>
        </x-slot:actions>
    </x-page-header>

    {{-- resources/js/app.js asks Staff Manager after the page has appeared, so that it never waits for the other app. --}}
    @if (Settings::newcomersEnabled())
        <p class="alert alert-info mb-6" role="status" data-newcomers="{{ route('newcomers.count') }}" hidden>
            <span data-newcomers-text></span> <a href="{{ route('newcomers.index') }}">{{ __('newcomers.show') }}</a>
        </p>
    @endif

    <section aria-labelledby="summary-heading" class="mb-8">
        <h2 id="summary-heading" class="sr-only">{{ __('dashboard.summary') }}</h2>
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([
                ['active', route('plans.index'), 'text-brand-800'],
                ['overdue', route('plans.index'), $stats['overdue'] > 0 ? 'text-red-700' : 'text-slate-900'],
                ['awaiting', route('plans.index'), 'text-violet-800'],
                ['starting', route('plans.index'), 'text-slate-900'],
            ] as [$key, $href, $color])
                <a href="{{ $href }}" class="card stat">
                    <span class="text-3xl font-semibold tabular-nums {{ $color }}">{{ $stats[$key] }}</span>
                    <span class="text-sm text-slate-600">{{ __('dashboard.stats.'.$key) }}</span>
                </a>
            @endforeach
        </div>
    </section>

    <div class="grid grid-cols-1 items-start gap-6 xl:grid-cols-3">
        <section class="card xl:col-span-2" aria-labelledby="active-heading">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                <h2 id="active-heading">{{ __('dashboard.active_plans') }}</h2>
                <a href="{{ route('plans.index') }}" class="text-sm">{{ __('app.nav.plans') }} →</a>
            </div>
            @if ($active->isEmpty())
                <div class="card-body text-sm text-slate-600">
                    <p>{{ __('dashboard.active_empty') }}</p>
                    <p class="mt-1">{{ __('dashboard.new_plan_hint') }}</p>
                </div>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($active as $plan)
                        @php($progress = $plan->progress())
                        <li class="grid gap-2 px-5 py-4 sm:grid-cols-[minmax(0,1fr)_16rem] sm:items-center">
                            <div class="min-w-0">
                                <a href="{{ route('plans.show', $plan) }}" class="font-semibold">{{ $plan->employee_name }}</a>
                                <p class="text-sm text-slate-600">
                                    {{ collect([$plan->job_title, $plan->team])->filter()->implode(' · ') }}
                                    @if ($plan->job_title || $plan->team) · @endif
                                    {{ $plan->start_date->isFuture() ? __('plans.starts', ['date' => Format::date($plan->start_date)]) : __('plans.started', ['date' => Format::date($plan->start_date)]) }}
                                    · {{ $plan->supervisor->name ?? __('plans.no_supervisor') }}
                                </p>
                                @if ($progress->overdue > 0 || $progress->awaitingConfirmation > 0)
                                    <p class="mt-1 flex flex-wrap gap-2">
                                        @if ($progress->overdue > 0)
                                            <span class="badge task-overdue"><span aria-hidden="true">!</span> {{ __('plans.overdue_count', ['count' => $progress->overdue]) }}</span>
                                        @endif
                                        @if ($progress->awaitingConfirmation > 0)
                                            <span class="badge task-awaiting-confirmation"><span aria-hidden="true">◐</span> {{ __('plans.awaiting_count', ['count' => $progress->awaitingConfirmation]) }}</span>
                                        @endif
                                    </p>
                                @endif
                            </div>
                            <div>
                                <x-progress-bar :progress="$progress" :label="$plan->employee_name" />
                                <p class="mt-1 text-xs text-slate-600">{{ __('plans.progress_label', ['finished' => $progress->finished, 'total' => $progress->total]) }}</p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="space-y-6">
            <section class="card" aria-labelledby="my-tasks-heading">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <h2 id="my-tasks-heading">{{ __('dashboard.my_tasks') }}</h2>
                    <a href="{{ route('tasks.mine') }}" class="text-sm">{{ __('dashboard.all_my_tasks') }} →</a>
                </div>
                @if ($myTasks->isEmpty())
                    <p class="card-body text-sm text-slate-600">{{ __('dashboard.my_tasks_empty') }}</p>
                @else
                    <ul>
                        @foreach ($myTasks as $task)
                            <x-task-item :task="$task" :today="$today" :due-soon-days="$dueSoonDays" return="dashboard" show-plan />
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($ownPlans->isNotEmpty())
                <section class="card card-body" aria-labelledby="own-heading">
                    <h2 id="own-heading" class="mb-3">{{ __('dashboard.own_plan') }}</h2>
                    @foreach ($ownPlans as $plan)
                        <a href="{{ route('plans.show', $plan) }}" class="font-medium">{{ $plan->employee_name }}</a>
                        <x-progress-bar :progress="$plan->progress()" class="mt-2" />
                    @endforeach
                </section>
            @endif

            @if ($recentlyCompleted->isNotEmpty())
                <section class="card card-body" aria-labelledby="completed-heading">
                    <h2 id="completed-heading" class="mb-3">{{ __('dashboard.recently_completed') }}</h2>
                    <ul class="space-y-2 text-sm">
                        @foreach ($recentlyCompleted as $plan)
                            <li class="flex flex-wrap items-center justify-between gap-2">
                                <a href="{{ route('plans.show', $plan) }}">{{ $plan->employee_name }}</a>
                                <span class="text-slate-600">{{ __('plans.completed_on', ['date' => Format::date($plan->completed_at)]) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
