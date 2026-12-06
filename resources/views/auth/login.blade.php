<x-guest-layout :title="__('auth.sign_in')">
    <h1 class="mb-1">{{ __('auth.sign_in') }}</h1>
    <p class="mb-6 text-sm text-slate-600">{{ __('auth.sign_in_intro') }}</p>
    <form method="POST" action="{{ route('login') }}" class="space-y-4" novalidate>
        @csrf
        <x-field name="email" type="email" :label="__('auth.email')" required autocomplete="username" autofocus />
        <x-field name="password" type="password" :label="__('auth.password')" required autocomplete="current-password" />
        <button type="submit" class="btn btn-primary w-full">{{ __('auth.sign_in') }}</button>
    </form>
    <p class="mt-6 text-xs text-slate-500">{{ __('auth.forgot_hint') }}</p>
</x-guest-layout>
