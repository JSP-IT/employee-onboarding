@use('App\Support\Format')
<x-app-layout :title="__('plans.my_tasks.title')">
    <x-page-header :title="__('plans.my_tasks.title')" :subtitle="__('plans.my_tasks.subtitle')" />
    <section class="card mb-6" aria-labelledby="open-heading">
        <h2 id="open-heading" class="px-5 py-4">{{ __('plans.my_tasks.open') }} <span class="text-slate-500">({{ $open->count() }})</span></h2>
        @if ($open->isEmpty())
            <p class="border-t border-slate-100 px-5 py-4 text-sm text-slate-600">{{ __('plans.my_tasks.empty') }}</p>
        @else
            <ul>
                @foreach ($open as $task)
                    <x-task-item :task="$task" :today="$today" :due-soon-days="$dueSoonDays" return="mine" show-plan />
                @endforeach
            </ul>
        @endif
    </section>
    <section class="card" aria-labelledby="completed-heading">
        <h2 id="completed-heading" class="px-5 py-4">{{ __('plans.my_tasks.completed') }}</h2>
        @if ($completed->isEmpty())
            <p class="border-t border-slate-100 px-5 py-4 text-sm text-slate-600">{{ __('plans.my_tasks.completed_empty') }}</p>
        @else
            <ul class="divide-y divide-slate-100 border-t border-slate-100">
                @foreach ($completed as $task)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                        <span><span class="badge task-done"><span aria-hidden="true">✓</span> {{ App\Enums\TaskStatus::Done->label() }}</span> <span class="ml-1 font-medium">{{ $task->title }}</span> · {{ __('plans.my_tasks.for', ['name' => $task->plan->employee_name]) }}</span>
                        <span class="text-slate-600">{{ Format::dateTime($task->completed_at) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-app-layout>
