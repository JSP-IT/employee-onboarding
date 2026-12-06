<x-app-layout :title="__('app.nav.users')">
    <x-page-header :title="__('admin.users.title')" :subtitle="__('admin.users.subtitle')">
        <x-slot:actions>
            @if (\App\Oidc\Settings::localLogin())
                <a href="{{ route('users.create') }}" class="btn btn-primary"><span aria-hidden="true">+</span> {{ __('admin.users.new') }}</a>
            @else
                <p class="text-sm text-slate-600">{{ __('sso.users_managed') }}</p>
            @endif
        </x-slot:actions>
    </x-page-header>
    <div class="card overflow-x-auto">
        <table class="table">
            <caption class="sr-only">{{ __('admin.users.title') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('auth.name') }}</th>
                <th scope="col">{{ __('auth.email') }}</th>
                <th scope="col">{{ __('admin.users.role') }}</th>
                <th scope="col" class="hidden md:table-cell">{{ __('admin.users.plans') }}</th>
                <th scope="col" class="hidden md:table-cell">{{ __('admin.users.last_login') }}</th>
                <th scope="col">{{ __('admin.users.state') }}</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @foreach ($users as $user)
                <tr>
                    <td><a href="{{ route('users.edit', $user) }}" class="font-medium">{{ $user->name }}</a></td>
                    <td>{{ $user->email }}</td>
                    <td>{{ $user->role->label() }}</td>
                    <td class="hidden md:table-cell">{{ __('admin.users.plans_value', ['supervised' => $user->supervised_plans_count, 'own' => $user->own_plans_count]) }}</td>
                    <td class="hidden md:table-cell">{{ \App\Support\Format::date($user->last_login_at) }}</td>
                    <td>
                        <span class="badge {{ $user->is_active ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-slate-100 text-slate-700 ring-slate-300' }}">
                            {{ $user->is_active ? __('admin.users.active') : __('admin.users.inactive') }}
                        </span>
                        @if ($user->locked_until?->isFuture())
                            <span class="badge bg-red-50 text-red-800 ring-red-200">{{ __('admin.users.locked') }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <section class="card card-body mt-6 text-sm" aria-labelledby="roles-heading">
        <h2 id="roles-heading" class="mb-2">{{ __('admin.users.roles_title') }}</h2>
        <ul class="space-y-1 text-slate-700">
            @foreach (\App\Enums\UserRole::cases() as $role)
                <li><span class="font-semibold">{{ $role->label() }}:</span> {{ $role->description() }}</li>
            @endforeach
        </ul>
    </section>
</x-app-layout>
