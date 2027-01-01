@use('App\Oidc\Settings')
@use('App\Support\Format')
<x-app-layout :title="__('plans.title')">
    <x-page-header :title="__('plans.title')" :subtitle="__('plans.subtitle')">
        <x-slot:actions>
            @if (Settings::newcomersEnabled())
                <a href="{{ route('newcomers.index') }}" class="btn btn-secondary">{{ __('newcomers.title') }}</a>
            @endif
            <a href="{{ route('plans.create') }}" class="btn btn-primary">+ {{ __('plans.new') }}</a>
        </x-slot:actions>
    </x-page-header>

    <nav class="mb-4 flex flex-wrap gap-2" aria-label="{{ __('plans.fields.status') }}">
        @foreach (['active', 'completed', 'archived', 'all'] as $key)
            @php
                $count = $key === 'all' ? $counts->sum() : ($counts[$key] ?? 0);
            @endphp
            <a href="{{ route('plans.index', array_filter(['status' => $key] + $filters)) }}" class="tab" @if ($status === $key) aria-current="page" @endif>
                {{ __('plans.filters.'.$key) }} <span class="tabular-nums">({{ $count }})</span>
            </a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('plans.index') }}" class="card card-body mb-6 flex flex-wrap items-end gap-3" role="search">
        <input type="hidden" name="status" value="{{ $status }}">
        <x-field name="q" type="search" :label="__('app.search')" :value="$filters['q'] ?? ''" :placeholder="__('plans.search_placeholder')" class="min-w-56 flex-1" />
        @if ($supervisors->isNotEmpty())
            <x-select name="supervisor" :label="__('plans.fields.supervisor')" :value="$filters['supervisor'] ?? ''" :options="$supervisors->all()" :placeholder="__('plans.all_supervisors')" class="min-w-48" />
        @endif
        <button type="submit" class="btn btn-secondary">{{ __('app.filter') }}</button>
        @if (($filters['q'] ?? null) || ($filters['supervisor'] ?? null))
            <a href="{{ route('plans.index', ['status' => $status]) }}" class="btn btn-secondary">{{ __('app.clear') }}</a>
        @endif
    </form>

    @if ($plans->isEmpty())
        <p class="card card-body text-slate-600">{{ __('plans.empty') }}</p>
    @else
        <div class="card overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('plans.fields.employee_name') }}</th>
                        <th scope="col">{{ __('plans.fields.start_date') }}</th>
                        <th scope="col">{{ __('plans.fields.supervisor') }}</th>
                        <th scope="col" class="w-64">{{ __('plans.fields.progress') }}</th>
                        <th scope="col">{{ __('plans.fields.next_deadline') }}</th>
                        <th scope="col">{{ __('plans.fields.status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($plans as $plan)
                        @php
                            $progress = $plan->progress();
                            $next = $plan->tasks->whereNull('completed_at')->sortBy(fn ($t) => $t->due_date->toDateString())->first();
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('plans.show', $plan) }}" class="font-medium">{{ $plan->employee_name }}</a>
                                <div class="text-xs text-slate-600">{{ collect([$plan->job_title, $plan->team])->filter()->implode(' · ') }}</div>
                            </td>
                            <td class="whitespace-nowrap"><time datetime="{{ Format::iso($plan->start_date) }}">{{ Format::date($plan->start_date) }}</time></td>
                            <td>{{ $plan->supervisor->name ?? __('plans.no_supervisor') }}</td>
                            <td>
                                <x-progress-bar :progress="$progress" :label="$plan->employee_name" />
                                @if ($progress->overdue > 0)
                                    <span class="badge task-overdue mt-1"><span aria-hidden="true">!</span> {{ __('plans.overdue_count', ['count' => $progress->overdue]) }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap">
                                @if ($next)
                                    <time datetime="{{ Format::iso($next->due_date) }}" @class(['font-medium text-red-700' => $next->due_date->lt($today)])>{{ Format::date($next->due_date) }}</time>
                                @else
                                    –
                                @endif
                            </td>
                            <td><x-plan-status :status="$plan->status" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-pagination :paginator="$plans" />
    @endif
</x-app-layout>
