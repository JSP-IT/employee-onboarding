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
        $suiteBar = \App\Suite\SuiteBar::shown(request());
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
        <div class="container-page flex min-h-16 flex-wrap items-center gap-x-2 py-2 sm:gap-x-4 md:flex-nowrap xl:gap-x-3">
            @if (\App\Oidc\Settings::suiteUrl() !== '')
                {{-- Always first, with the full name. Below 768 px on a thin row of its own above the app's name. --}}
                <a href="{{ \App\Oidc\Settings::suiteUrl() }}/" class="nav-link shrink-0 whitespace-nowrap max-md:-ml-2 max-md:px-2 max-md:py-1 max-md:text-xs" data-suite-link><span aria-hidden="true">←</span> {{ __('sso.suite_link') }}</a>
                <span class="basis-full md:hidden" data-suite-row></span>
            @endif
            @if ($suiteBar)
                {{-- The bell appears when GET /suite-bar answers (resources/js/app.js). On a narrow screen it is beside the account. --}}
                <a href="{{ \App\Oidc\Settings::suiteUrl() }}/notifications" class="nav-link suite-bell max-md:order-1" data-suite-bell hidden>
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                    <span class="sr-only">{{ __('app.suite_bar.notifications') }}</span>
                    <span class="suite-bell-badge" data-suite-bell-badge hidden><span aria-hidden="true" data-suite-bell-count></span><span class="sr-only" data-suite-bell-text></span></span>
                </a>
                <span class="sr-only" aria-live="polite" data-suite-bell-live></span>
            @endif
            <a href="{{ route('dashboard') }}" class="flex items-center gap-2 font-semibold text-white no-underline hover:no-underline {{ $suiteBar ? 'max-md:grow max-md:basis-0 max-[24rem]:text-sm' : '' }}">
                <x-logo class="h-7 w-7 shrink-0" />
                <span class="leading-tight sm:whitespace-nowrap">{{ __('app.name') }}</span>
            </a>
            @can('admin')
                @if (\App\Support\IsolatedMode::on())
                    <span class="badge bg-white/15 text-white ring-white/50" title="{{ __('app.isolated.notice') }}" data-isolated-badge>{{ __('app.isolated.badge') }}</span>
                @endif
            @endcan
            <nav class="hidden flex-1 items-center gap-1 xl:flex" aria-label="{{ __('app.nav.main') }}">
                @foreach ($nav as [$route, $pattern, $label])
                    <a href="{{ route($route) }}" class="nav-link px-2.5 whitespace-nowrap" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
                @can('admin')
                    @foreach ($adminNav as [$route, $pattern, $label])
                        <a href="{{ route($route) }}" class="nav-link px-2.5 whitespace-nowrap" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                @endcan
            </nav>
            <div class="{{ $suiteBar ? 'max-md:order-2 md:ml-auto' : 'ml-auto' }} flex items-center gap-2">
                {{-- On a phone the languages are in the account menu, and the name is an icon. --}}
                <div class="hidden sm:block"><x-locale-switch dark /></div>
                <details class="relative">
                    <summary class="nav-link flex cursor-pointer list-none items-center gap-1 px-2 sm:px-3">
                        <span class="sr-only">{{ __('app.nav.account_menu') }}:</span>
                        <svg class="h-5 w-5 sm:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                        <span class="sr-only sm:not-sr-only sm:max-w-24 sm:truncate lg:max-w-40 xl:max-w-24" title="{{ auth()->user()->name }}">{{ auth()->user()->name }}</span> <span aria-hidden="true">▾</span>
                    </summary>
                    <div class="absolute right-0 z-20 mt-2 w-60 rounded-lg border border-slate-200 bg-surface p-2 text-sm text-slate-800 shadow-lg">
                        <p class="px-2 py-1 text-xs text-slate-500">{{ auth()->user()->email }} · {{ auth()->user()->role->label() }}</p>
                        <div class="px-2 py-1 sm:hidden"><x-locale-switch /></div>
                        <a href="{{ route('account') }}" class="block rounded px-2 py-1.5 text-slate-800 hover:bg-slate-100">{{ __('app.nav.account') }}</a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="w-full rounded px-2 py-1.5 text-left hover:bg-slate-100">{{ __('app.nav.logout') }}</button>
                        </form>
                    </div>
                </details>
            </div>
        </div>
        <details class="border-t border-white/10 xl:hidden">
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
    @if ($suiteBar)
        {{-- The administrators' messages of the suite, filled in by resources/js/app.js. --}}
        <section class="container-page mt-4 flex flex-col gap-2" aria-label="{{ __('app.suite_bar.messages') }}" hidden
            data-suite-bar @if (\App\Suite\SuiteLanguage::pageMayReload(request())) data-follow-language @endif data-url="{{ route('suite-bar') }}" data-dismiss-url="{{ url('/suite-bar/messages') }}" data-csrf="{{ csrf_token() }}"
            data-label-info="{{ __('app.suite_bar.info') }}" data-label-warning="{{ __('app.suite_bar.warning') }}"
            data-read-more="{{ __('app.suite_bar.read_more') }}" data-dismiss="{{ __('app.suite_bar.dismiss') }}"></section>
    @endif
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
