<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_administrators_reach_the_admin_pages(): void
    {
        foreach ([$this->employee(), $this->supervisor()] as $user) {
            $this->actingAs($user)->get(route('users.index'))->assertForbidden();
            $this->actingAs($user)->get(route('settings'))->assertForbidden();
            $this->actingAs($user)->post(route('users.store'), [])->assertForbidden();
        }
        $this->actingAs($this->admin())->get(route('users.index'))->assertOk();
    }

    public function test_an_administrator_adds_and_edits_users(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'New Person', 'email' => 'New@Example.com', 'role' => 'supervisor', 'locale' => 'fi',
            'is_active' => '1', 'password' => 'another long password',
        ])->assertRedirect(route('users.index'));

        $user = User::query()->where('email', 'new@example.com')->sole();
        $this->assertSame(UserRole::Supervisor, $user->role);
        $this->assertTrue(Hash::check('another long password', $user->password));

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Duplicate', 'email' => 'new@example.com', 'role' => 'employee', 'locale' => 'fi', 'password' => 'another long password',
        ])->assertSessionHasErrors('email');
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Weak', 'email' => 'weak@example.com', 'role' => 'employee', 'locale' => 'fi', 'password' => 'short',
        ])->assertSessionHasErrors('password');
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Odd', 'email' => 'odd@example.com', 'role' => 'owner', 'locale' => 'fi', 'password' => 'another long password',
        ])->assertSessionHasErrors('role');

        $this->actingAs($admin)->put(route('users.update', $user), [
            'name' => 'Renamed', 'email' => 'new@example.com', 'role' => 'employee', 'locale' => 'en', 'is_active' => '1', 'password' => '',
        ])->assertRedirect(route('users.index'));
        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertTrue(Hash::check('another long password', $user->fresh()->password));

        $this->actingAs($admin)->get(route('users.edit', $user))->assertOk()->assertSee(__('admin.users.delete'));
    }

    public function test_the_last_active_administrator_is_kept(): void
    {
        $admin = $this->admin(['email' => 'admin@example.com']);
        $input = ['name' => $admin->name, 'email' => 'admin@example.com', 'locale' => 'en', 'is_active' => '1'];

        $this->actingAs($admin)->put(route('users.update', $admin), $input + ['role' => 'supervisor'])->assertSessionHasErrors('role');
        $this->actingAs($admin)->put(route('users.update', $admin), ['is_active' => '0', 'role' => 'admin'] + $input)->assertSessionHasErrors('is_active');
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);

        $other = $this->admin();
        $this->actingAs($other)->put(route('users.update', $admin), $input + ['role' => 'supervisor'])->assertSessionHasNoErrors();
        $this->assertSame(UserRole::Supervisor, $admin->fresh()->role);
    }

    public function test_settings_are_validated_and_saved(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('settings.update'), ['due_soon_days' => 'soon', 'retention_months' => '12'])->assertSessionHasErrors('due_soon_days');
        $this->actingAs($admin)->put(route('settings.update'), ['due_soon_days' => '3', 'retention_months' => '121'])->assertSessionHasErrors('retention_months');
        $this->actingAs($admin)->put(route('settings.update'), [
            'organization_name' => 'Example Ltd', 'due_soon_days' => '5', 'retention_months' => '0',
        ])->assertSessionHasNoErrors();

        $settings = Setting::current();
        $this->assertSame('Example Ltd', $settings->organization_name);
        $this->assertSame(5, $settings->due_soon_days);
        $this->assertSame(0, $settings->retention_months);
    }
}
