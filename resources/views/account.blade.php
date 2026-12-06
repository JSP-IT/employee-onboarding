<x-app-layout :title="__('app.nav.account')">
    <x-page-header :title="__('account.title')" :subtitle="$user->email.' · '.$user->role->label()" />
    <div class="grid gap-6 lg:grid-cols-2">
        <form method="POST" action="{{ route('account.update') }}" class="card card-body space-y-4" novalidate>
            @csrf
            @method('PUT')
            <h2>{{ __('account.profile') }}</h2>
            <x-field name="name" :label="__('auth.name')" :value="$user->name" required maxlength="100" autocomplete="name" />
            <x-select name="locale" :label="__('app.language')" :value="$user->preferredLocale()"
                      :options="collect(config('app.supported_locales'))->mapWithKeys(fn ($l) => [$l => __('app.languages.'.$l)])->all()" />
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
        </form>
        @if (\App\Oidc\Settings::localLogin() && $user->hasPassword())
        <form method="POST" action="{{ route('account.password') }}" class="card card-body space-y-4" novalidate>
            @csrf
            @method('PUT')
            <h2>{{ __('account.change_password') }}</h2>
            <x-field name="current_password" type="password" :label="__('account.current_password')" required autocomplete="current-password" />
            <x-field name="password" type="password" :label="__('account.new_password')" required autocomplete="new-password"
                     :hint="__('auth.password_hint', ['min' => \App\Models\User::MIN_PASSWORD_LENGTH])" />
            <x-field name="password_confirmation" type="password" :label="__('auth.password_confirm')" required autocomplete="new-password" />
            <p class="text-xs text-slate-600">{{ __('account.password_sessions') }}</p>
            <button type="submit" class="btn btn-primary">{{ __('account.change_password') }}</button>
        </form>
        @elseif ($user->usesSingleSignOn())
            <section class="card card-body space-y-2" aria-labelledby="sign-in-heading">
                <h2 id="sign-in-heading">{{ __('sso.sign_in') }}</h2>
                <p class="text-sm text-slate-700">{{ __('sso.account_note') }}</p>
            </section>
        @endif
    </div>
    <section class="card card-body mt-6 max-w-3xl space-y-3" aria-labelledby="privacy-heading">
        <h2 id="privacy-heading">{{ __('account.privacy') }}</h2>
        <p class="text-sm text-slate-600">{{ __('account.privacy_text') }}</p>
        <a href="{{ route('account.data') }}" class="btn btn-secondary">⤓ {{ __('account.download') }}</a>
    </section>
</x-app-layout>
