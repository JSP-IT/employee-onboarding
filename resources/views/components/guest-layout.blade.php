@props(['title' => null, 'refresh' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    @if ($refresh !== null)
        <meta http-equiv="refresh" content="0;url={{ $refresh }}">
    @endif
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ __('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="flex min-h-screen flex-col items-center justify-center bg-backdrop px-4 py-10">
<main id="main" class="w-full max-w-md">
    @if (\App\Oidc\Settings::suiteUrl() !== '')
        <a href="{{ \App\Oidc\Settings::suiteUrl() }}/" class="mb-4 inline-block text-sm"><span aria-hidden="true">←</span> {{ __('sso.suite_link') }}</a>
    @endif
    <div class="mb-6 flex items-center justify-between">
        <div class="flex items-center gap-2 text-lg font-semibold text-brand-900">
            <x-logo class="h-8 w-8" />
            <span>{{ __('app.name') }}</span>
        </div>
        <x-locale-switch />
    </div>
    <x-flash />
    <div class="card card-body">
        {{ $slot }}
    </div>
</main>
</body>
</html>
