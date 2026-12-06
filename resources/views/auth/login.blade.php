@php
    $sso = \App\Oidc\Settings::enabled();
    $localLogin = \App\Oidc\Settings::localLogin();
    $provider = \App\Oidc\Settings::providerName();
@endphp
<x-guest-layout :title="__('auth.sign_in')">
    <h1 class="mb-1">{{ __('auth.sign_in') }}</h1>
    <p class="mb-6 text-sm text-slate-600">{{ __('auth.sign_in_intro') }}</p>
    @if ($sso)
        <a href="{{ route('oidc.login') }}" class="btn btn-primary w-full">{{ $provider !== null ? __('sso.button_named', ['name' => $provider]) : __('sso.button') }}</a>
        @if ($localLogin)
            <p class="my-5 text-center text-sm text-slate-600">{{ __('sso.or_password') }}</p>
        @endif
    @endif
    @if ($localLogin)
        <form method="POST" action="{{ route('login') }}" class="space-y-4" novalidate>
            @csrf
            <x-field name="email" type="email" :label="__('auth.email')" required autocomplete="username" :autofocus="! $sso" />
            <x-field name="password" type="password" :label="__('auth.password')" required autocomplete="current-password" />
            <button type="submit" class="btn {{ $sso ? 'btn-secondary' : 'btn-primary' }} w-full">{{ __('auth.sign_in') }}</button>
        </form>
        <p class="mt-6 text-xs text-slate-500">{{ __('auth.forgot_hint') }}</p>
    @endif
</x-guest-layout>
