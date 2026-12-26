@use('App\Support\Format')
@use('Carbon\CarbonImmutable')
@use('App\Booking\Workspace')
{{-- A desk or room from Office Booking for the newcomer's first days (App\Booking\Workspace). --}}
@php
    $days = fn (array $dates) => collect($dates)->map(fn (string $date) => Format::date(CarbonImmutable::parse($date)))->implode(', ');
    $outcome = session('workspace');
    $cancel = session('workspace_cancel');
    $search = $workspace['search'];
    $formErrors = $workspace['errors'];
    $postErrors = collect(['type', 'resource', 'dates', 'dates.*'])->contains(fn (string $key) => $errors->has($key));
@endphp
<section id="workspace" class="card card-body space-y-5" aria-labelledby="workspace-heading">
    <div>
        <h2 id="workspace-heading">{{ __('workspace.title') }}</h2>
        <p class="mt-1 text-sm text-slate-600">{{ $workspace['off'] ? __('workspace.isolated') : __('workspace.intro') }}</p>
    </div>

    {{-- What happened when booking or cancelling: the page comes back here and moves the focus to it. --}}
    <div id="workspace-result" tabindex="-1" data-focus-target class="space-y-3 focus:outline-none" aria-live="polite">
        @if (is_array($outcome))
            @if (($outcome['booked'] ?? []) !== [])
                <div class="alert alert-success" role="status">
                    <p class="font-medium">{{ __('workspace.outcome.booked') }}</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($outcome['booked'] as $date => $resource)
                            <li><time datetime="{{ $date }}">{{ Format::date(CarbonImmutable::parse($date)) }}</time>: {{ $resource }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if (($outcome['skipped'] ?? []) !== [])
                <div class="alert alert-warning">
                    <p class="font-medium">{{ __('workspace.outcome.skipped') }}</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($outcome['skipped'] as $date => $text)
                            <li><time datetime="{{ $date }}">{{ Format::date(CarbonImmutable::parse($date)) }}</time>: {{ $text }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if (($outcome['signIn'] ?? false) && ($outcome['failed'] ?? []) === [])
                <div class="alert alert-error" role="alert">
                    {{ __('workspace.errors.sign_in') }} <a href="{{ $workspace['signInUrl'] }}">{{ __('workspace.sign_in') }}</a>
                </div>
            @endif
            @if (($outcome['failed'] ?? []) !== [])
                <div class="alert alert-error space-y-2" role="alert">
                    <p class="font-medium">{{ __('workspace.outcome.failed') }}</p>
                    <ul class="list-disc pl-5">
                        @foreach ($outcome['failed'] as $date => $message)
                            <li><time datetime="{{ $date }}">{{ Format::date(CarbonImmutable::parse($date)) }}</time>: {{ $message }}</li>
                        @endforeach
                    </ul>
                    @if (($outcome['booked'] ?? []) !== [])
                        <p>{{ __('workspace.outcome.kept') }}</p>
                    @endif
                    @if ($outcome['signIn'] ?? false)
                        <p><a href="{{ $workspace['signInUrl'] }}">{{ __('workspace.sign_in') }}</a></p>
                    @elseif (is_array($outcome['retry'] ?? null))
                        <form method="POST" action="{{ route('plans.bookings.store', $plan) }}">
                            @csrf
                            <input type="hidden" name="type" value="{{ $outcome['retry']['type'] }}">
                            <input type="hidden" name="resource" value="{{ $outcome['retry']['resource'] }}">
                            @foreach ($outcome['retry']['dates'] as $date)
                                <input type="hidden" name="dates[]" value="{{ $date }}">
                            @endforeach
                            <button type="submit" class="btn btn-secondary btn-sm">{{ __('workspace.retry') }}</button>
                        </form>
                    @endif
                </div>
            @endif
        @endif
        @if (is_array($cancel))
            <div class="alert {{ ($cancel['ok'] ?? false) ? 'alert-success' : 'alert-error' }}" role="{{ ($cancel['ok'] ?? false) ? 'status' : 'alert' }}">
                {{ $cancel['message'] ?? '' }}
                @if ($cancel['signIn'] ?? false)
                    <a href="{{ $workspace['signInUrl'] }}">{{ __('workspace.sign_in') }}</a>
                @endif
            </div>
        @endif
        @if ($postErrors)
            <div class="alert alert-error" role="alert">{{ $errors->first('type') ?: $errors->first('resource') ?: $errors->first('dates') ?: $errors->first('dates.*') }}</div>
        @endif
    </div>

    @if ($workspace['bookings']->isNotEmpty())
        <div>
            <h3 class="text-base font-semibold text-slate-900">{{ __('workspace.bookings') }}</h3>
            <ul class="mt-2 divide-y divide-slate-200 rounded-lg border border-slate-200" data-workspace-bookings>
                @foreach ($workspace['bookings'] as $booking)
                    <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                        <div class="min-w-0">
                            <p class="font-medium text-slate-900">
                                <time datetime="{{ Format::iso($booking->date) }}">{{ Format::date($booking->date) }}</time> · {{ $booking->resource_name }}
                            </p>
                            <p class="text-sm text-slate-600">
                                {{ __('workspace.types.'.$booking->resource_type) }}@if ($booking->resource_location) · {{ $booking->resource_location }}@endif
                                @if ($booking->starts_at && $booking->ends_at)
                                    · {{ $booking->starts_at->setTimezone(config('app.timezone'))->format('H:i') }}–{{ $booking->ends_at->setTimezone(config('app.timezone'))->format('H:i') }}
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="badge {{ $booking->isActive() ? 'status-active' : 'status-archived' }}">
                                <span aria-hidden="true">{{ $booking->isActive() ? '✓' : '✕' }}</span> {{ __('workspace.status.'.$booking->status) }}
                            </span>
                            @if ($booking->url)
                                <a href="{{ $booking->url }}" target="_blank" rel="noopener noreferrer" class="text-sm">{{ __('workspace.open') }} <span aria-hidden="true">↗</span><span class="sr-only"> ({{ __('workspace.new_tab') }})</span></a>
                            @endif
                            @if ($booking->isActive() && ! $workspace['off'])
                                <form method="POST" action="{{ route('plan-bookings.destroy', $booking) }}" data-confirm="{{ __('workspace.cancel_confirm') }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm">{{ __('workspace.cancel') }}<span class="sr-only">: {{ Format::date($booking->date) }}, {{ $booking->resource_name }}</span></button>
                                </form>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($workspace['off'])
        {{-- Isolated mode: nothing can be booked or cancelled. --}}
    @elseif (! $workspace['signedIn'])
        <p class="alert alert-warning">{{ __('workspace.sign_in_needed') }} <a href="{{ $workspace['signInUrl'] }}">{{ __('workspace.sign_in') }}</a></p>
    @else
        <form method="GET" action="{{ route('plans.show', $plan) }}#workspace-results" class="space-y-4" novalidate>
            <fieldset @if (isset($formErrors['type'])) aria-describedby="workspace-type-error" @endif>
                <legend class="label">{{ __('workspace.form.type') }}</legend>
                <div class="flex flex-wrap gap-4">
                    @foreach (Workspace::TYPES as $type)
                        <label class="inline-flex items-center gap-2 text-sm text-slate-800">
                            <input type="radio" name="workspace_type" value="{{ $type }}" @checked($workspace['form']['type'] === $type) required>
                            {{ __('workspace.types.'.$type) }}
                        </label>
                    @endforeach
                </div>
                @isset($formErrors['type'])
                    <p id="workspace-type-error" class="field-error">{{ $formErrors['type'] }}</p>
                @endisset
            </fieldset>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="workspace-from" class="label">{{ __('workspace.form.from') }}</label>
                    <input id="workspace-from" type="date" name="workspace_from" value="{{ $workspace['form']['from'] }}" min="{{ $workspace['today'] }}" class="input" required
                           aria-describedby="workspace-from-hint{{ isset($formErrors['from']) ? ' workspace-from-error' : '' }}" @isset($formErrors['from']) aria-invalid="true" @endisset>
                    <p id="workspace-from-hint" class="hint">{{ __('workspace.form.from_hint') }}</p>
                    @isset($formErrors['from'])
                        <p id="workspace-from-error" class="field-error">{{ $formErrors['from'] }}</p>
                    @endisset
                </div>
                <div>
                    <label for="workspace-days" class="label">{{ __('workspace.form.days') }}</label>
                    <input id="workspace-days" type="number" name="workspace_days" value="{{ $workspace['form']['days'] }}" min="1" max="{{ Workspace::MAX_DAYS }}" step="1" class="input" required
                           aria-describedby="workspace-days-hint{{ isset($formErrors['days']) ? ' workspace-days-error' : '' }}" @isset($formErrors['days']) aria-invalid="true" @endisset>
                    <p id="workspace-days-hint" class="hint">{{ __('workspace.form.days_hint', ['max' => Workspace::MAX_DAYS]) }}</p>
                    @isset($formErrors['days'])
                        <p id="workspace-days-error" class="field-error">{{ $formErrors['days'] }}</p>
                    @endisset
                </div>
            </div>
            <button type="submit" class="btn btn-secondary">{{ __('workspace.form.show') }}</button>
        </form>
    @endif

    @if (is_array($search))
        <div id="workspace-results" tabindex="-1" data-focus-target class="space-y-3 focus:outline-none" aria-live="polite">
            <h3 class="text-base font-semibold text-slate-900">{{ __('workspace.results.title') }}</h3>
            @if (isset($search['failure']))
                <div class="alert alert-error" role="alert">
                    {{ $search['failure'] }}
                    @if ($search['signIn'])
                        <a href="{{ $workspace['signInUrl'] }}">{{ __('workspace.sign_in') }}</a>
                    @else
                        <a href="{{ request()->fullUrl() }}#workspace-results">{{ __('workspace.retry') }}</a>
                    @endif
                </div>
            @else
                @if ($search['closed'] !== [] && $search['dates'] !== [])
                    <p class="alert alert-warning">{{ __('workspace.results.closed', ['days' => $days($search['closed'])]) }}</p>
                @endif
                @if ($search['dates'] === [])
                    <p class="alert alert-warning">{{ __('workspace.results.all_closed') }}</p>
                @elseif ($search['resources'] === [])
                    <p class="alert alert-warning">{{ __('workspace.results.none.'.$search['type'], ['days' => $days($search['dates'])]) }}</p>
                @else
                    <form method="POST" action="{{ route('plans.bookings.store', $plan) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="type" value="{{ $search['type'] }}">
                        @foreach ($search['dates'] as $date)
                            <input type="hidden" name="dates[]" value="{{ $date }}">
                        @endforeach
                        <fieldset>
                            <legend class="label">{{ __('workspace.results.pick', ['days' => $days($search['dates'])]) }}</legend>
                            <ul class="space-y-2">
                                @foreach ($search['resources'] as $resource)
                                    <li>
                                        <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-800 hover:bg-slate-50">
                                            <input type="radio" name="resource" value="{{ $resource->id }}" class="mt-1" required @checked($loop->first)>
                                            <span>
                                                <span class="font-medium text-slate-900">{{ $resource->name }}</span>
                                                @if ($resource->location || $resource->capacity)
                                                    <span class="block text-slate-600">{{ collect([$resource->location, $resource->capacity ? __('workspace.results.capacity', ['count' => $resource->capacity]) : null])->filter()->implode(' · ') }}</span>
                                                @endif
                                            </span>
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                        </fieldset>
                        <button type="submit" class="btn btn-primary">{{ __('workspace.results.book') }}</button>
                    </form>
                @endif
            @endif
        </div>
    @endif
</section>
