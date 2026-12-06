@if ($paginator->hasPages())
    <nav class="mt-4 flex items-center justify-between text-sm" aria-label="{{ __('app.pagination.label') }}">
        <p class="text-slate-600">{{ __('app.pagination.showing', ['from' => $paginator->firstItem(), 'to' => $paginator->lastItem(), 'total' => $paginator->total()]) }}</p>
        <div class="flex gap-2">
            @if ($paginator->onFirstPage())
                <span class="btn-secondary btn opacity-50" aria-disabled="true">{{ __('app.pagination.previous') }}</span>
            @else
                <a class="btn-secondary btn" href="{{ $paginator->previousPageUrl() }}" rel="prev">{{ __('app.pagination.previous') }}</a>
            @endif
            @if ($paginator->hasMorePages())
                <a class="btn-secondary btn" href="{{ $paginator->nextPageUrl() }}" rel="next">{{ __('app.pagination.next') }}</a>
            @else
                <span class="btn-secondary btn opacity-50" aria-disabled="true">{{ __('app.pagination.next') }}</span>
            @endif
        </div>
    </nav>
@endif
