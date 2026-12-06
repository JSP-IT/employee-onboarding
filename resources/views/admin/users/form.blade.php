@php($editing = $user->exists)
@php($roleManaged = \App\Oidc\Settings::enabled() && ($user->oidc_subject !== null || ! \App\Oidc\Settings::localLogin()))
<x-app-layout :title="$editing ? $user->name : __('admin.users.new')">
    <x-page-header :title="$editing ? $user->name : __('admin.users.new')" />
    <form method="POST" action="{{ $editing ? route('users.update', $user) : route('users.store') }}" class="card card-body max-w-2xl space-y-4" novalidate>
        @csrf
        @if ($editing) @method('PUT') @endif
        <x-field name="name" :label="__('auth.name')" :value="$user->name" required maxlength="100" />
        <x-field name="email" type="email" :label="__('auth.email')" :value="$user->email" required maxlength="255" />
        <x-select name="role" :label="__('admin.users.role')" :value="$user->role" required :hint="$roleManaged ? __('sso.role_managed') : null"
                  :options="collect(\App\Enums\UserRole::cases())->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all()" />
        <ul class="hint space-y-0.5">
            @foreach (\App\Enums\UserRole::cases() as $role)
                <li><span class="font-semibold">{{ $role->label() }}:</span> {{ $role->description() }}</li>
            @endforeach
        </ul>
        <x-select name="locale" :label="__('app.language')" :value="$user->locale ?? app()->getLocale()"
                  :options="collect(config('app.supported_locales'))->mapWithKeys(fn ($l) => [$l => __('app.languages.'.$l)])->all()" />
        @if (\App\Oidc\Settings::localLogin())
            <x-field name="password" type="password" autocomplete="new-password" :required="! $editing"
                     :label="$editing ? __('admin.users.new_password') : __('auth.password')"
                     :hint="$editing ? __('admin.users.new_password_hint', ['min' => \App\Models\User::MIN_PASSWORD_LENGTH]) : __('admin.users.initial_password_hint', ['min' => \App\Models\User::MIN_PASSWORD_LENGTH])" />
        @endif
        <label class="flex items-center gap-2 text-sm">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" class="h-4 w-4" @checked(old('is_active', $user->is_active ?? true))>
            {{ __('admin.users.active_label') }}
        </label>
        @error('is_active') <p class="field-error">{{ $message }}</p> @enderror
        <div class="flex gap-2">
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
            <a href="{{ route('users.index') }}" class="btn btn-secondary">{{ __('app.cancel') }}</a>
        </div>
    </form>
    @if ($editing)
        <div class="mt-6 grid max-w-4xl gap-6 md:grid-cols-2">
            <section class="card card-body space-y-3" aria-labelledby="data-heading">
                <h2 id="data-heading">{{ __('admin.users.personal_data') }}</h2>
                <p class="text-sm text-slate-600">{{ __('admin.users.export_text') }}</p>
                <a href="{{ route('users.data', $user) }}" class="btn btn-secondary">⤓ {{ __('admin.users.export') }}</a>
            </section>
            @unless ($user->is(auth()->user()))
                <form method="POST" action="{{ route('users.destroy', $user) }}" class="card card-body space-y-3 border-red-200" data-confirm="{{ __('admin.users.delete_confirm') }}" aria-labelledby="delete-heading">
                    @csrf
                    @method('DELETE')
                    <h2 id="delete-heading">{{ __('admin.users.delete_title') }}</h2>
                    <p class="text-sm text-slate-600">{{ __('admin.users.delete_text', ['own' => $user->own_plans_count]) }}</p>
                    @if ($user->supervised_plans_count > 0)
                        <p class="text-sm font-medium">{{ __('admin.users.delete_supervised', ['count' => $user->supervised_plans_count]) }}</p>
                        <x-select name="new_supervisor_id" :label="__('admin.users.new_supervisor')" :options="$supervisors->all()" required placeholder="–" />
                    @endif
                    <p class="hint">{{ __('admin.users.deactivate_hint') }}</p>
                    @error('delete') <p class="field-error">{{ $message }}</p> @enderror
                    <button type="submit" class="btn btn-danger">{{ __('admin.users.delete') }}</button>
                </form>
            @endunless
        </div>
    @endif
</x-app-layout>
