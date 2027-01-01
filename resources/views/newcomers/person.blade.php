@use('App\Support\Format')
<div class="min-w-0">
    <p class="font-medium text-slate-900">
        @if ($person->url)
            <a href="{{ $person->url }}" target="_blank" rel="noopener noreferrer">{{ $person->name }} <span aria-hidden="true">↗</span><span class="sr-only"> ({{ __('newcomers.in_app', ['app' => $app]) }}, {{ __('workspace.new_tab') }})</span></a>
        @else
            {{ $person->name }}
        @endif
    </p>
    <p class="text-sm text-slate-600">
        {{ collect([$person->jobTitle, $person->team])->filter()->implode(' · ') }}
        @if ($person->jobTitle !== '' || $person->team !== '') · @endif
        {{ __($person->start->gt($today) ? 'newcomers.starts' : 'newcomers.started', ['date' => Format::date($person->start)]) }}
        @if ($person->supervisorName !== null) · {{ __('newcomers.supervisor', ['name' => $person->supervisorName]) }} @endif
    </p>
</div>
