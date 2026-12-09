@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ __('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen">
<a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-50 focus:rounded focus:bg-surface focus:px-3 focus:py-2">{{ __('app.skip_to_content') }}</a>
@auth
    @php
        $user = auth()->user();
        $nav = [['dashboard', 'dashboard', $user->canSupervise() ? __('app.nav.dashboard') : __('app.nav.my_onboarding')]];
        if ($user->canSupervise()) {
            $nav[] = ['plans.index', 'plans.*', __('app.nav.plans')];
        }
        $nav[] = ['tasks.mine', 'tasks.mine', __('app.nav.my_tasks')];
        if ($user->canSupervise()) {
            $nav[] = ['templates.index', 'templates.*', __('app.nav.templates')];
        }
        $adminNav = [
            ['users.index', 'users.*', __('app.nav.users')],
            ['settings', 'settings', __('app.nav.settings')],
        ];
    @endphp
    <header class="bg-header text-white">
        <div class="container-page flex h-16 items-center gap-4">
            @if (\App\Oidc\Settings::suiteUrl() !== '')
                <a href="{{ \App\Oidc\Settings::suiteUrl() }}/" class="nav-link whitespace-nowrap text-sm"><span aria-hidden="true">←</span> {{ __('sso.suite_link') }}</a>
            @endif
            <a href="{{ route('dashboard') }}" class="flex items-center gap-2 font-semibold text-white no-underline hover:no-underline">
                <x-logo class="h-7 w-7" />
                <span>{{ __('app.name') }}</span>
            </a>
            <nav class="hidden flex-1 items-center gap-1 lg:flex" aria-label="{{ __('app.nav.main') }}">
                @foreach ($nav as [$route, $pattern, $label])
                    <a href="{{ route($route) }}" class="nav-link" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
                @can('admin')
                    @foreach ($adminNav as [$route, $pattern, $label])
                        <a href="{{ route($route) }}" class="nav-link" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                @endcan
            </nav>
            <div class="ml-auto flex items-center gap-2">
                <x-locale-switch dark />
                <details class="relative">
                    <summary class="nav-link cursor-pointer list-none">
                        <span class="sr-only">{{ __('app.nav.account_menu') }}:</span> {{ auth()->user()->name }} <span aria-hidden="true">▾</span>
                    </summary>
                    <div class="absolute right-0 z-20 mt-2 w-60 rounded-lg border border-slate-200 bg-surface p-2 text-sm text-slate-800 shadow-lg">
                        <p class="px-2 py-1 text-xs text-slate-500">{{ auth()->user()->email }} · {{ auth()->user()->role->label() }}</p>
                        <a href="{{ route('account') }}" class="block rounded px-2 py-1.5 text-slate-800 hover:bg-slate-100">{{ __('app.nav.account') }}</a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="w-full rounded px-2 py-1.5 text-left hover:bg-slate-100">{{ __('app.nav.logout') }}</button>
                        </form>
                    </div>
                </details>
            </div>
        </div>
        <details class="border-t border-white/10 lg:hidden">
            <summary class="container-page cursor-pointer py-2 text-sm font-medium">{{ __('app.nav.menu') }}</summary>
            <nav class="container-page flex flex-col gap-1 pb-3" aria-label="{{ __('app.nav.main') }}">
                @foreach ($nav as [$route, $pattern, $label])
                    <a href="{{ route($route) }}" class="nav-link" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
                @can('admin')
                    @foreach ($adminNav as [$route, $pattern, $label])
                        <a href="{{ route($route) }}" class="nav-link" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                @endcan
            </nav>
        </details>
    </header>
@endauth
<main id="main" class="container-page py-6 sm:py-8">
    <x-flash />
    {{ $slot }}
</main>
<footer class="container-page pb-8 text-xs text-slate-500">
    {{ __('app.footer') }}
</footer>
</body>
</html>
