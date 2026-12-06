@use('App\Support\Format')
<x-app-layout :title="__('app.nav.my_onboarding')">
    <x-page-header :title="__('dashboard.employee.title', ['name' => auth()->user()->name])" :subtitle="__('dashboard.employee.subtitle')" />

    @forelse ($ownPlans as $plan)
        @php
            $progress = $plan->progress();
            $plan->tasks->each(fn ($t) => $t->setRelation('plan', $plan));
            $next = $plan->tasks->filter(fn ($t) => ! $t->isFinished())->sortBy(fn ($t) => $t->due_date->toDateString().'-'.$t->id)->take(5);
        @endphp
        <section class="card mb-6" aria-labelledby="plan-{{ $plan->id }}-heading">
            <div class="card-body space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="plan-{{ $plan->id }}-heading">{{ collect([$plan->job_title, $plan->team])->filter()->implode(' · ') ?: $plan->employee_name }}</h2>
                        <p class="text-sm text-slate-600">{{ $plan->start_date->isFuture() ? __('plans.starts', ['date' => Format::date($plan->start_date)]) : __('plans.started', ['date' => Format::date($plan->start_date)]) }} · {{ __('plans.fields.supervisor') }}: {{ $plan->supervisor->name ?? __('plans.no_supervisor') }}</p>
                    </div>
                    <x-plan-status :status="$plan->status" />
                </div>
                <x-progress-bar :progress="$progress" large />
                <p class="text-sm text-slate-700">{{ __('plans.progress_label', ['finished' => $progress->finished, 'total' => $progress->total]) }}</p>
                @if ($plan->welcome_message)
                    <figure class="rounded-lg bg-brand-50 p-4">
                        <blockquote class="prose-text text-slate-800">{{ $plan->welcome_message }}</blockquote>
                        @if ($plan->supervisor)
                            <figcaption class="mt-2 text-sm font-medium text-brand-900">— {{ __('dashboard.employee.message_from', ['name' => $plan->supervisor->name]) }}</figcaption>
                        @endif
                    </figure>
                @endif
            </div>
            @if ($next->isNotEmpty())
                <h3 class="border-t border-slate-200 px-5 pt-4 text-base font-semibold">{{ __('dashboard.employee.next') }}</h3>
                <ul class="mt-2">
                    @foreach ($next as $task)
                        <x-task-item :task="$task" :today="$today" :due-soon-days="$dueSoonDays" return="dashboard" />
                    @endforeach
                </ul>
            @endif
            <div class="border-t border-slate-200 px-5 py-4">
                <a href="{{ route('plans.show', $plan) }}" class="btn btn-secondary">{{ __('dashboard.employee.view_plan') }} →</a>
            </div>
        </section>
    @empty
        <div class="card card-body mb-6 text-slate-700">{{ __('dashboard.employee.no_plan') }}</div>
    @endforelse

    @php
        $forOthers = $myTasks->filter(fn ($t) => $t->plan->employee_user_id !== auth()->id());
    @endphp
    @if ($forOthers->isNotEmpty())
        <section class="card" aria-labelledby="others-heading">
            <h2 id="others-heading" class="border-b border-slate-200 px-5 py-4">{{ __('dashboard.employee.tasks_for_others') }}</h2>
            <ul>
                @foreach ($forOthers as $task)
                    <x-task-item :task="$task" :today="$today" :due-soon-days="$dueSoonDays" return="dashboard" show-plan />
                @endforeach
            </ul>
        </section>
    @endif
</x-app-layout>
