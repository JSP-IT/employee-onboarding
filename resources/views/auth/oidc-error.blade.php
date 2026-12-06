<x-guest-layout :title="__('sso.error_title')">
    <h1 class="mb-2">{{ __('sso.error_title') }}</h1>
    <p class="text-sm text-slate-700" role="alert">{{ $message }}</p>
    <a href="{{ route('login') }}" class="btn btn-primary mt-6">{{ __('sso.back_to_sign_in') }}</a>
</x-guest-layout>
