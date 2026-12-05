@props(['code', 'title', 'message'])
<x-guest-layout :title="$title">
    <p class="text-sm font-semibold text-brand-700">{{ $code }}</p>
    <h1 class="mt-1">{{ $title }}</h1>
    <p class="mt-2 text-sm text-slate-600">{{ $message }}</p>
    <a href="{{ url('/') }}" class="btn btn-primary mt-6">{{ __('errors.home') }}</a>
</x-guest-layout>
