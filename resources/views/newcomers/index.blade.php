@use('App\Support\Format')
@use('App\Newcomers\StaffNewcomers')
{{-- The new people of Staff Manager, first those without a plan (App\Newcomers\StaffNewcomers). --}}
@php
    $app = StaffNewcomers::appName();
    [$done, $open] = collect($list->people)->partition(fn ($p) => $plans->has($p->id));
    $known = ['sign_in', 'forbidden', 'unsupported', 'unreachable', 'invalid'];
@endphp
<x-app-layout :title="__('newcomers.title')">
    <x-page-header :title="__('newcomers.title')" :subtitle="__('newcomers.intro', ['app' => $app, 'back' => StaffNewcomers::DAYS_BACK, 'ahead' => StaffNewcomers::DAYS_AHEAD])">
        <x-slot:actions>
            <a href="{{ route('plans.create') }}" class="btn btn-secondary">+ {{ __('plans.new') }}</a>
        </x-slot:actions>
    </x-page-header>

    @if (! $list->known())
        <div class="alert alert-warning" role="alert" id="newcomers-unknown">
            {{ __('newcomers.errors.'.(in_array($list->state, $known, true) ? $list->state : 'unreachable'), ['app' => $app]) }}
            @if ($list->state === 'sign_in')
                <a href="{{ route('oidc.login', ['next' => route('newcomers.index', [], false)]) }}">{{ __('workspace.sign_in') }}</a>
            @endif
            {{ __('newcomers.by_hand') }}
        </div>
    @elseif ($list->people === [])
        <p class="card card-body text-slate-600">{{ __('newcomers.nobody', ['app' => $app]) }}</p>
    @else
        @if ($list->more)
            <p class="alert alert-warning mb-6">{{ __('newcomers.more', ['app' => $app]) }}</p>
        @endif
        <section class="card mb-6" aria-labelledby="newcomers-open">
            <h2 id="newcomers-open" class="border-b border-slate-200 px-5 py-4">{{ __('newcomers.open') }}</h2>
            @if ($open->isEmpty())
                <p class="card-body text-sm text-slate-600">{{ __('newcomers.none') }}</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($open as $person)
                        <li class="space-y-3 px-5 py-4" data-newcomer="{{ $person->id }}">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                @include('newcomers.person')
                                <a href="{{ route('plans.create', ['newcomer' => $person->id]) }}" class="btn btn-primary" aria-label="{{ __('newcomers.make_for', ['name' => $person->name]) }}">{{ __('newcomers.make') }}</a>
                            </div>
                            @if ($alike[$person->id]->isNotEmpty())
                                <div class="rounded-lg bg-slate-50 px-4 py-3 text-sm">
                                    <p>{{ __('newcomers.alike') }}</p>
                                    <ul class="mt-2 space-y-2">
                                        @foreach ($alike[$person->id] as $plan)
                                            <li class="flex flex-wrap items-center justify-between gap-3">
                                                <span><a href="{{ route('plans.show', $plan) }}">{{ $plan->employee_name }}</a> · {{ $plan->start_date->isFuture() ? __('plans.starts', ['date' => Format::date($plan->start_date)]) : __('plans.started', ['date' => Format::date($plan->start_date)]) }}</span>
                                                <form method="POST" action="{{ route('newcomers.connect') }}">
                                                    @csrf
                                                    <input type="hidden" name="newcomer" value="{{ $person->seal(auth()->user()) }}">
                                                    <input type="hidden" name="plan" value="{{ $plan->id }}">
                                                    <button type="submit" class="btn btn-secondary" aria-label="{{ __('newcomers.connect_for', ['name' => $plan->employee_name]) }}">{{ __('newcomers.connect') }}</button>
                                                </form>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
        @if ($done->isNotEmpty())
            <section class="card mb-6" aria-labelledby="newcomers-done">
                <h2 id="newcomers-done" class="border-b border-slate-200 px-5 py-4">{{ __('newcomers.done') }}</h2>
                <ul class="divide-y divide-slate-100">
                    @foreach ($done as $person)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4" data-newcomer="{{ $person->id }}">
                            @include('newcomers.person')
                            @can('view', $plans[$person->id])
                                <a href="{{ route('plans.show', $plans[$person->id]) }}" class="btn btn-secondary" aria-label="{{ __('newcomers.open_plan_for', ['name' => $person->name]) }}">{{ __('newcomers.open_plan') }}</a>
                            @else
                                <span class="text-sm text-slate-600">{{ __('newcomers.others_plan') }}</span>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
    <p class="hint">{{ __('newcomers.hint', ['app' => $app]) }}</p>
</x-app-layout>
