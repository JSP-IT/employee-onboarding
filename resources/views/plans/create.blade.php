@use('App\Newcomers\StaffNewcomers')
@use('App\Oidc\Settings')
<x-app-layout :title="__('plans.create_title')">
    <x-page-header :title="__('plans.create_title')" :subtitle="__('plans.create_intro')" />
    <form method="POST" action="{{ route('plans.store') }}" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]" novalidate>
        @csrf
        <div class="card card-body space-y-4">
            @if ($sealed)
                <div class="rounded-lg bg-brand-50 p-4 text-sm text-slate-800" data-from-staff>
                    <p>{{ __('newcomers.from', ['app' => StaffNewcomers::appName()]) }}</p>
                    @if ($newcomer?->supervisorName !== null && auth()->user()->isAdmin() && ! $supervisorFound)
                        <p class="mt-1">{{ __('newcomers.supervisor_there', ['app' => StaffNewcomers::appName(), 'name' => $newcomer->supervisorName]) }}</p>
                    @endif
                </div>
                <input type="hidden" name="newcomer" value="{{ $sealed }}">
            @elseif (Settings::newcomersEnabled())
                <p class="text-sm"><a href="{{ route('newcomers.index') }}">{{ __('newcomers.title') }} →</a></p>
            @endif
            @error('newcomer')
                <p class="alert alert-error" role="alert">{{ $message }} <a href="{{ route('newcomers.index') }}">{{ __('newcomers.title') }}</a></p>
            @enderror
            @include('plans._form')
        </div>
        <fieldset class="card card-body space-y-3 self-start">
            <legend class="sr-only">{{ __('plans.fields.templates') }}</legend>
            <h2 aria-hidden="true">{{ __('plans.fields.templates') }}</h2>
            <p class="hint">{{ __('plans.fields.templates_hint') }}</p>
            @forelse ($templates as $template)
                <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm hover:bg-slate-50">
                    <input type="checkbox" name="templates[]" value="{{ $template->id }}" class="mt-0.5 h-4 w-4"
                           @checked(in_array($template->id, array_map('intval', old('templates', [])), true))>
                    <span>
                        <span class="font-medium text-slate-900">{{ $template->name }}</span>
                        <span class="block text-xs text-slate-600">{{ trans_choice('plans.tasks_count', $template->tasks_count, ['count' => $template->tasks_count]) }}</span>
                    </span>
                </label>
            @empty
                <p class="text-sm text-slate-600">{{ __('plans.no_templates') }}</p>
            @endforelse
            <div class="flex gap-2 pt-2">
                <button type="submit" class="btn btn-primary">{{ __('plans.create') }}</button>
                <a href="{{ route('plans.index') }}" class="btn btn-secondary">{{ __('app.cancel') }}</a>
            </div>
        </fieldset>
    </form>
</x-app-layout>
