@props(['dark' => false])
<div class="flex items-center gap-1" role="group" aria-label="{{ __('app.language') }}">
    @foreach (config('app.supported_locales') as $code)
        <form method="POST" action="{{ route('locale', $code) }}">
            @csrf
            <button type="submit" lang="{{ $code }}"
                    class="rounded px-2 py-1 text-xs font-semibold uppercase {{ app()->getLocale() === $code ? ($dark ? 'bg-white text-brand-900' : 'bg-brand-700 text-white') : ($dark ? 'text-slate-200 hover:bg-white/10' : 'text-slate-700 hover:bg-slate-200') }}"
                    @if (app()->getLocale() === $code) aria-pressed="true" @else aria-pressed="false" @endif
                    title="{{ __('app.languages.'.$code) }}">{{ $code }}</button>
        </form>
    @endforeach
</div>
