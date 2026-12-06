@props(['progress', 'large' => false, 'label' => null])
<div {{ $attributes->merge(['class' => 'flex items-center gap-3']) }}>
    <progress class="progress {{ $large ? 'progress-lg' : '' }} {{ $progress->isComplete() ? 'progress-complete' : '' }}"
              value="{{ $progress->percent() }}" max="100"
              aria-label="{{ $label ?? __('plans.fields.progress') }}: {{ __('plans.progress_label', ['finished' => $progress->finished, 'total' => $progress->total]) }}"></progress>
    <span class="w-12 shrink-0 text-right text-sm font-semibold tabular-nums text-slate-800">{{ __('plans.progress_percent', ['percent' => $progress->percent()]) }}</span>
</div>
