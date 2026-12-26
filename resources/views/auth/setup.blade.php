<x-guest-layout :title="__('auth.setup.title')">
    <h1 class="mb-1">{{ __('auth.setup.title') }}</h1>
    <p class="mb-6 text-sm text-slate-600">{{ $needsCode ? __('auth.setup.intro_again') : __('auth.setup.intro') }}</p>
    <form method="POST" action="{{ route('setup') }}" class="space-y-4" novalidate>
        @csrf
        @if ($needsCode)
            <x-field name="code" :label="__('auth.setup.code')" required maxlength="100" autocomplete="off" :hint="__('auth.setup.code_hint')" />
        @else
            <x-field name="organization_name" :label="__('auth.setup.organization')" autocomplete="organization" />
        @endif
        <x-field name="name" :label="__('auth.name')" required autocomplete="name" />
        <x-field name="email" type="email" :label="__('auth.email')" required autocomplete="username" />
        <x-field name="password" type="password" :label="__('auth.password')" required autocomplete="new-password"
                 :hint="__('auth.password_hint', ['min' => \App\Models\User::MIN_PASSWORD_LENGTH])" />
        <x-field name="password_confirmation" type="password" :label="__('auth.password_confirm')" required autocomplete="new-password" />
        <button type="submit" class="btn btn-primary w-full">{{ __('auth.setup.submit') }}</button>
    </form>
</x-guest-layout>
