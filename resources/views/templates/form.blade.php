@php($editing = $template->exists)
<x-app-layout :title="$editing ? __('templates.edit_title') : __('templates.create_title')">
    <x-page-header :title="$editing ? __('templates.edit_title') : __('templates.create_title')" />
    <form method="POST" action="{{ $editing ? route('templates.update', $template) : route('templates.store') }}" class="card card-body max-w-2xl space-y-4" novalidate>
        @csrf
        @if ($editing) @method('PUT') @endif
        <x-field name="name" :label="__('templates.name')" :value="$template->name" required maxlength="150" />
        <x-field name="description" type="textarea" rows="4" :label="__('templates.description')" :value="$template->description" maxlength="2000" />
        <label class="flex items-start gap-2 text-sm">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" class="mt-0.5 h-4 w-4" @checked(old('is_active', $template->is_active))>
            <span><span class="font-medium">{{ __('templates.active') }}</span><br><span class="text-slate-600">{{ __('templates.active_hint') }}</span></span>
        </label>
        <div class="flex gap-2">
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
            <a href="{{ $editing ? route('templates.show', $template) : route('templates.index') }}" class="btn btn-secondary">{{ __('app.cancel') }}</a>
        </div>
    </form>
</x-app-layout>
