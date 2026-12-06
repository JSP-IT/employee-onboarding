<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery';

    public function test_guests_are_sent_to_the_sign_in_page(): void
    {
        User::factory()->create();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('plans.index'))->assertRedirect(route('login'));
        $this->get(route('tasks.mine'))->assertRedirect(route('login'));
        $this->get(route('templates.index'))->assertRedirect(route('login'));
    }

    public function test_first_run_setup_creates_an_administrator(): void
    {
        $this->get(route('login'))->assertRedirect(route('setup'));

        $this->post(route('setup'), [
            'organization_name' => 'Example Ltd',
            'name' => 'First Admin',
            'email' => 'Admin@Example.com',
            'password' => 'a long enough password',
            'password_confirmation' => 'a long enough password',
        ])->assertRedirect(route('dashboard'));

        $user = User::query()->sole();
        $this->assertSame('admin@example.com', $user->email);
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertSame('Example Ltd', Setting::current()->organization_name);
        $this->assertAuthenticatedAs($user);
    }

    public function test_setup_is_closed_once_a_user_exists(): void
    {
        User::factory()->create();

        $this->get(route('setup'))->assertRedirect(route('login'));
        $this->post(route('setup'), [
            'name' => 'Intruder',
            'email' => 'intruder@example.com',
            'password' => 'a long enough password',
            'password_confirmation' => 'a long enough password',
        ])->assertRedirect(route('login'));

        $this->assertSame(1, User::query()->count());
        $this->assertGuest();
    }

    public function test_setup_requires_a_strong_enough_password(): void
    {
        $this->post(route('setup'), [
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors('password');

        $this->assertSame(0, User::query()->count());
    }

    public function test_a_user_can_sign_in_and_out(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);

        $this->post(route('login'), ['email' => 'USER@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_wrong_password_and_unknown_email_give_the_same_error(): void
    {
        User::factory()->create(['email' => 'user@example.com']);

        $wrongPassword = $this->from(route('login'))->post(route('login'), ['email' => 'user@example.com', 'password' => 'wrong password']);
        $unknownEmail = $this->from(route('login'))->post(route('login'), ['email' => 'nobody@example.com', 'password' => 'wrong password']);

        $wrongPassword->assertRedirect(route('login'))->assertSessionHasErrors(['email' => __('auth.failed')]);
        $unknownEmail->assertRedirect(route('login'))->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();
    }

    public function test_the_account_is_locked_after_repeated_failures(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login'), ['email' => 'user@example.com', 'password' => 'wrong password']);
        }
        $this->assertTrue($user->fresh()->locked_until->isFuture());

        // Even the right password is refused while the account is locked.
        $this->travel(1)->minutes();
        $this->post(route('login'), ['email' => 'user@example.com', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(15)->minutes();
        $this->post(route('login'), ['email' => 'user@example.com', 'password' => self::PASSWORD])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->locked_until);
    }

    public function test_sign_in_attempts_are_rate_limited(): void
    {
        User::factory()->create(['email' => 'user@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login'), ['email' => 'other@example.com', 'password' => 'wrong password'])->assertRedirect();
        }
        $this->post(route('login'), ['email' => 'other@example.com', 'password' => 'wrong password'])->assertTooManyRequests();
    }

    public function test_a_deactivated_user_cannot_sign_in(): void
    {
        User::factory()->inactive()->create(['email' => 'user@example.com']);

        $this->post(route('login'), ['email' => 'user@example.com', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_user_deactivated_during_a_session_is_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->update(['is_active' => false]);

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_signed_in_users_are_sent_away_from_the_sign_in_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('login'))->assertRedirect(route('dashboard'));
    }
}
