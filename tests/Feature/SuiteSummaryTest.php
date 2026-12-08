<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/summary for the JSP-IT Business Suite dashboard (integration contract 1). */
class SuiteSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // The default template's plan starting on Monday 2026-12-07 has two supervisor tasks due on 2026-12-03 and
        // 2026-12-07, and an employee task due on 2026-12-09 that asks for confirmation.
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    }

    private function summary(?string $token, ?string $language = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($language !== null) {
            $headers['Accept-Language'] = $language;
        }

        return $this->get('/api/suite/summary', $headers);
    }

    /** @return array<string, array{id: string, label: string, value: int, tone: string, url: string}> */
    private function items(TestResponse $response): array
    {
        return collect($response->json('items'))->keyBy('id')->all();
    }

    private function tokenFor(User $user): string
    {
        return $this->provider->sign($this->provider->person('sub-'.$user->id, $user->email, $user->role->value));
    }

    public function test_the_endpoint_is_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->summary('anything')->assertNotFound();
    }

    public function test_a_missing_or_invalid_token_gets_401(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $admin = $this->provider->person('sub-admin', 'admin@example.com', 'admin');

        $this->summary(null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')->assertHeader('Cache-Control', 'no-store, private');
        $invalid = [
            'garbage' => 'not.a.token',
            'unknown key' => $this->provider->signWithUnknownKey($admin),
            'bad signature' => $this->provider->signWithWrongKey($admin),
            'wrong issuer' => $this->provider->sign(['iss' => 'https://elsewhere.example.test/realms/suite'] + $admin),
            'wrong audience' => $this->provider->sign(['aud' => ['suite-portal', 'another-app']] + $admin),
            'expired' => $this->provider->sign(['exp' => now()->getTimestamp() - 120] + $admin),
            'no subject' => $this->provider->sign(['sub' => ''] + $admin),
        ];
        foreach ($invalid as $name => $token) {
            $response = $this->summary($token);
            $this->assertSame(401, $response->status(), $name);
            $response->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        }
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_person_without_a_role_or_a_deactivated_user_gets_403(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        $this->summary($this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'editor')))->assertForbidden();

        $this->employee(['email' => 'gone@example.com', 'is_active' => false]);
        $this->summary($this->provider->sign($this->provider->person('sub-gone', 'gone@example.com', 'employee')))->assertForbidden();

        $this->supervisor(['email' => 'unverified@example.com']);
        $claims = $this->provider->person('sub-u', 'unverified@example.com', 'supervisor');
        $claims['email_verified'] = false;
        $this->summary($this->provider->sign($claims))->assertForbidden();
    }

    public function test_a_supervisor_gets_translated_items_that_link_to_the_pages(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $this->plan($supervisor, $this->employee());
        // The plan of another supervisor is not counted.
        $this->plan($this->supervisor(), null, ['employee_name' => 'Other Person']);

        // The suite dashboard's token has several audiences.
        $claims = $this->provider->person('sub-sanna', 'sanna@example.com', 'supervisor');
        $claims['aud'] = ['suite-portal', self::CLIENT_ID, 'another-app'];
        $token = $this->provider->sign($claims);

        $response = $this->summary($token, 'fi')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $response->headers->getCookies(), 'The endpoint is stateless.');
        $response->assertJsonPath('contract', 1)->assertJsonPath('app', self::CLIENT_ID);
        $items = $this->items($response);
        $this->assertSame(['my_open_tasks', 'my_overdue_tasks', 'overdue_tasks', 'active_plans'], array_keys($items));
        $this->assertSame(['Omat avoimet tehtävät', 2, 'neutral'], [$items['my_open_tasks']['label'], $items['my_open_tasks']['value'], $items['my_open_tasks']['tone']]);
        $this->assertSame([2, 'danger'], [$items['my_overdue_tasks']['value'], $items['my_overdue_tasks']['tone']]);
        $this->assertSame([2, 'danger'], [$items['overdue_tasks']['value'], $items['overdue_tasks']['tone']]);
        $this->assertSame([1, 'neutral'], [$items['active_plans']['value'], $items['active_plans']['tone']]);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/my-tasks', $items['my_open_tasks']['url']);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/plans?status=active', $items['active_plans']['url']);
        foreach ($items as $item) {
            $this->assertStringStartsWith(FakeOidcProvider::BASE_URL.'/', $item['url']);
            $route = Route::getRoutes()->match(request()->create((string) parse_url($item['url'], PHP_URL_PATH)));
            $this->assertTrue($route->named('tasks.mine', 'plans.index'), $item['url']);
        }

        $english = $this->items($this->summary($token, 'en-GB,en;q=0.8')->assertOk());
        $this->assertSame('My open tasks', $english['my_open_tasks']['label']);
        $this->assertSame('Onboardings in progress', $english['active_plans']['label']);

        // Other languages get the application's default language.
        $this->assertSame('Omat avoimet tehtävät', $this->items($this->summary($token, 'de-DE,de;q=0.9'))['my_open_tasks']['label']);

        // The token linked the existing user by their verified email address.
        $this->assertSame('sub-sanna', $supervisor->refresh()->oidc_subject);
    }

    public function test_the_numbers_respect_the_persons_permissions(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $this->plan($this->supervisor(), null, ['employee_name' => 'Other Person']);
        $admin = $this->admin();

        $all = $this->items($this->summary($this->tokenFor($admin))->assertOk());
        $this->assertSame([0, 'neutral'], [$all['my_open_tasks']['value'], $all['my_open_tasks']['tone']]);
        $this->assertSame([4, 2], [$all['overdue_tasks']['value'], $all['active_plans']['value']]);

        // An employee sees their own tasks and the completed tasks that wait for their confirmation, not the plans.
        $mine = $this->items($this->summary($this->tokenFor($employee))->assertOk());
        $this->assertSame(['my_open_tasks', 'my_overdue_tasks', 'to_confirm'], array_keys($mine));
        $this->assertSame([1, 0, 0], [$mine['my_open_tasks']['value'], $mine['my_overdue_tasks']['value'], $mine['to_confirm']['value']]);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/', $mine['to_confirm']['url']);

        $plan->tasks()->where('responsible', 'employee')->update(['completed_at' => now(), 'completed_by_id' => $employee->id]);
        $mine = $this->items($this->summary($this->tokenFor($employee))->assertOk());
        $this->assertSame([0, 1, 'warning'], [$mine['my_open_tasks']['value'], $mine['to_confirm']['value'], $mine['to_confirm']['tone']]);
        $this->actingAs($employee->refresh())->get(route('dashboard'))->assertOk()->assertSee('/tasks/'.$plan->tasks()->where('responsible', 'employee')->sole()->id.'/confirm', false);

        // The role comes from the token: the same person as a supervisor gets the supervisor's items.
        $this->assertSame(UserRole::Employee, $employee->role);
        $promoted = $this->provider->sign($this->provider->person('sub-'.$employee->id, $employee->email, 'supervisor'));
        $this->assertCount(4, $this->items($this->summary($promoted)->assertOk()));
        $this->assertSame(UserRole::Supervisor, $employee->refresh()->role);
    }
}
