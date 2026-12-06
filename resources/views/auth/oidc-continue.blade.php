{{-- Shown for a moment after single sign-on: moves on to the page the person wanted (see OidcController::callback). --}}
<x-guest-layout :title="__('sso.continue_title')" :refresh="$next">
    <h1 class="mb-2">{{ __('sso.continue_title') }}</h1>
    <a href="{{ $next }}" class="btn btn-primary mt-4">{{ __('sso.continue') }}</a>
</x-guest-layout>
