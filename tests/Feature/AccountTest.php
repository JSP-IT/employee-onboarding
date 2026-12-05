<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_update_their_own_details(): void
    {
        $user = $this->employee(['locale' => 'en']);

        $this->actingAs($user)->put(route('account.update'), ['name' => 'New Name', 'locale' => 'fi'])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('fi', $user->locale);

        $this->actingAs($user)->put(route('account.update'), ['name' => 'X', 'locale' => 'sv'])->assertSessionHasErrors('locale');
    }

    public function test_changing_the_password_requires_the_current_one(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->put(route('account.password'), [
            'current_password' => 'wrong password', 'password' => 'a new long password', 'password_confirmation' => 'a new long password',
        ])->assertSessionHasErrors('current_password');
        $this->actingAs($user)->put(route('account.password'), [
            'current_password' => 'correct horse battery', 'password' => 'a new long password', 'password_confirmation' => 'different',
        ])->assertSessionHasErrors('password');

        $this->actingAs($user)->put(route('account.password'), [
            'current_password' => 'correct horse battery', 'password' => 'a new long password', 'password_confirmation' => 'a new long password',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('a new long password', $user->fresh()->password));
    }

    public function test_the_language_can_be_switched_before_and_after_signing_in(): void
    {
        $this->post(route('locale', 'en'))->assertRedirect();
        $this->assertSame('en', session('locale'));
        $this->post(route('locale', 'sv'))->assertNotFound();

        $user = $this->employee(['locale' => 'en']);
        $this->actingAs($user)->post(route('locale', 'fi'))->assertRedirect();
        $this->assertSame('fi', $user->fresh()->locale);
        $this->actingAs($user)->get(route('dashboard'))->assertSee('lang="fi"', false)->assertSee(__('app.nav.my_onboarding', [], 'fi'));
    }
}
