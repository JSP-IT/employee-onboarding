<x-app-layout :title="__('plans.edit_title')">
    <x-page-header :title="__('plans.edit_title')" :subtitle="$plan->employee_name" />
    <form method="POST" action="{{ route('plans.update', $plan) }}" class="card card-body max-w-3xl space-y-4" novalidate>
        @csrf
        @method('PUT')
        @include('plans._form')
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" name="shift_deadlines" value="1" class="mt-0.5 h-4 w-4" @checked(old('shift_deadlines', true))>
            <span><span class="font-medium">{{ __('plans.fields.shift_deadlines') }}</span><br><span class="text-slate-600">{{ __('plans.fields.shift_hint') }}</span></span>
        </label>
        <div class="flex gap-2">
            <button type="submit" class="btn btn-primary">{{ __('app.save') }}</button>
            <a href="{{ route('plans.show', $plan) }}" class="btn btn-secondary">{{ __('app.cancel') }}</a>
        </div>
    </form>
</x-app-layout>
