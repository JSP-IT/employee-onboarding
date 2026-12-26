@use('App\Support\Format')
<x-app-layout :title="__('app.nav.settings')">
    <x-page-header :title="__('admin.settings.title')" />
    @if (\App\Support\IsolatedMode::on())
        <div class="alert-info alert mb-6" role="note" data-isolated-notice>
            <p>{{ __('app.isolated.notice') }}</p>
            @if (\App\Support\IsolatedMode::ignored() !== [])
                <p class="mt-1">{{ __('app.isolated.ignored', ['names' => implode(', ', \App\Support\IsolatedMode::ignored())]) }}</p>
            @endif
        </div>
    @endif
    <form method="POST" action="{{ route('settings.update') }}" class="grid gap-6 lg:grid-cols-2" novalidate>
        @csrf
        @method('PUT')
        <section class="card card-body space-y-4" aria-labelledby="general-heading">
            <h2 id="general-heading">{{ __('admin.settings.general') }}</h2>
            <x-field name="organization_name" :label="__('admin.settings.organization_name')" :value="$settings->organization_name" maxlength="200" :hint="__('admin.settings.organization_hint')" />
            <x-field name="due_soon_days" type="number" min="0" max="30" :label="__('admin.settings.due_soon_days')" :value="$settings->due_soon_days" required :hint="__('admin.settings.due_soon_hint')" />
        </section>
        <section class="card card-body space-y-4" aria-labelledby="retention-heading">
            <h2 id="retention-heading">{{ __('admin.settings.retention') }}</h2>
            <p class="text-sm text-slate-600">{{ __('admin.settings.retention_text') }}</p>
            <x-field name="retention_months" type="number" min="0" max="120" :label="__('admin.settings.retention_months')" :value="$settings->retention_months" required :hint="__('admin.settings.retention_hint')" />
            <dl class="dl-grid">
                <dt>{{ __('admin.settings.last_purge') }}</dt>
                <dd>{{ $settings->last_purge_at ? Format::dateTime($settings->last_purge_at) : __('admin.settings.never') }}</dd>
            </dl>
        </section>
        <div class="lg:col-span-2">
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
        </div>
    </form>
</x-app-layout>
