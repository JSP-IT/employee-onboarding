@use('App\Support\Format')
<x-app-layout :title="__('templates.title')">
    <x-page-header :title="__('templates.title')" :subtitle="__('templates.subtitle')">
        <x-slot:actions>
            <a href="{{ route('templates.create') }}" class="btn btn-primary">+ {{ __('templates.new') }}</a>
        </x-slot:actions>
    </x-page-header>
    @if ($templates->isEmpty())
        <p class="card card-body text-slate-600">{{ __('templates.empty') }}</p>
    @else
        <ul class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($templates as $template)
                <li class="card card-body flex flex-col gap-2">
                    <div class="flex items-start justify-between gap-2">
                        <h2><a href="{{ route('templates.show', $template) }}">{{ $template->name }}</a></h2>
                        @unless ($template->is_active)
                            <span class="badge status-archived">{{ __('templates.inactive') }}</span>
                        @endunless
                    </div>
                    @if ($template->description)
                        <p class="text-sm text-slate-600">{{ Str::limit($template->description, 180) }}</p>
                    @endif
                    <p class="mt-auto pt-2 text-xs text-slate-500">
                        {{ __('templates.counts', ['stages' => $template->stages_count, 'tasks' => $template->tasks_count]) }}
                        · {{ __('templates.last_updated', ['date' => Format::date($template->updated_at)]) }}
                    </p>
                </li>
            @endforeach
        </ul>
    @endif
</x-app-layout>
