<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanBooking;
use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOfficeBooking;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** A desk or room from Office Booking for a newcomer's first days, on the plan's page (App\Booking\Workspace). */
class WorkspaceBookingTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    private FakeOfficeBooking $office;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-08. The plans start on Monday 2027-01-04.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
    }

    private function enable(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->office = FakeOfficeBooking::install();
    }

    /** The tokens that single sign-on keeps in the session. */
    private function withTokens(User $user, int $expiresIn = 300, string $access = 'access-1', string $refresh = 'refresh-1'): void
    {
        $this->provider->refreshToken = $refresh;
        $this->withSession([SessionTokens::SESSION_KEY => ['user' => $user->id, 'access' => $access, 'refresh' => $refresh, 'expires' => now()->getTimestamp() + $expiresIn]]);
    }

    private function newcomerPlan(User $supervisor, ?User $employee = null, array $attributes = []): Plan
    {
        return $this->plan($supervisor, $employee, $attributes + ['employee_name' => 'Nora Newcomer', 'start_date' => '2027-01-04']);
    }

    private function search(Plan $plan, string $type = 'desk', string $from = '2027-01-04', int|string $days = 3): TestResponse
    {
        return $this->get(route('plans.show', ['plan' => $plan, 'workspace_type' => $type, 'workspace_from' => $from, 'workspace_days' => $days]));
    }

    /** @param list<string> $dates */
    private function book(Plan $plan, string $resource, array $dates, string $type = 'desk'): TestResponse
    {
        return $this->post(route('plans.bookings.store', $plan), ['type' => $type, 'resource' => $resource, 'dates' => $dates]);
    }

    private function row(Plan $plan, User $bookedBy, string $date, array $attributes = []): PlanBooking
    {
        $row = new PlanBooking;
        $row->forceFill($attributes + [
            'plan_id' => $plan->id, 'date' => $date, 'attempt' => 1, 'booking_id' => '999', 'resource_name' => 'Desk 1',
            'resource_location' => 'Open office', 'resource_type' => 'desk', 'status' => PlanBooking::ACTIVE,
            'url' => FakeOfficeBooking::PUBLIC_URL.'/bookings/999', 'booked_by_id' => $bookedBy->id,
        ])->save();

        return $row;
    }

    /** @return list<string> */
    private function headerOf(Request $request, string $name): array
    {
        return $request->header($name);
    }

    public function test_without_single_sign_on_or_the_booking_address_the_section_is_hidden(): void
    {
        Http::preventStrayRequests();
        config(['oidc.booking_url' => FakeOfficeBooking::URL]);
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $row = $this->row($plan, $supervisor, '2027-01-04');
        $this->actingAs($supervisor);

        $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('id="workspace"', false)->assertDontSee('Workspace for the first days');
        $this->book($plan, '11', ['2027-01-04'])->assertNotFound();
        $this->delete(route('plan-bookings.destroy', $row))->assertNotFound();

        // Single sign-on without SUITE_BOOKING_URL.
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        config(['oidc.booking_url' => '']);
        $this->withTokens($supervisor);
        $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('id="workspace"', false);
        $this->search($plan)->assertOk()->assertDontSee('Workspace for the first days');
        $this->book($plan, '11', ['2027-01-04'])->assertNotFound();
        $this->delete(route('plan-bookings.destroy', $row))->assertNotFound();
        $this->assertTrue($row->refresh()->isActive());

        // An address that is not a web address stops the start.
        config(['oidc.booking_url' => 'office-booking:8080']);
        $this->assertContains('SUITE_BOOKING_URL must start with https:// or http://.', Settings::problems());
        config(['oidc.booking_url' => FakeOfficeBooking::URL]);
        $this->assertSame([], Settings::problems());
    }

    public function test_only_the_people_who_may_change_an_onboarding_in_progress_can_book(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $employee = $this->employee(['locale' => 'en']);
        $otherSupervisor = $this->supervisor(['locale' => 'en']);
        $admin = $this->admin(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor, $employee);
        $row = $this->row($plan, $supervisor, '2027-01-04');

        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('Workspace for the first days')->assertSee('Show free');

        // The newcomer sees their own plan, but not the section, and cannot book or cancel.
        $this->actingAs($employee);
        $this->withTokens($employee);
        $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('id="workspace"', false)->assertDontSee('Show free');
        $this->search($plan)->assertOk()->assertDontSee('Desk 1');
        $this->book($plan, '11', ['2027-01-04'])->assertForbidden();
        $this->delete(route('plan-bookings.destroy', $row))->assertForbidden();

        // The supervisor of another plan cannot open this one, book or cancel.
        $this->actingAs($otherSupervisor);
        $this->withTokens($otherSupervisor);
        $this->get(route('plans.show', $plan))->assertForbidden();
        $this->book($plan, '11', ['2027-01-04'])->assertForbidden();
        $this->delete(route('plan-bookings.destroy', $row))->assertForbidden();

        // An administrator can.
        $this->actingAs($admin);
        $this->withTokens($admin);
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('Workspace for the first days');

        // Not for a completed or archived onboarding.
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        foreach ([PlanStatus::Completed, PlanStatus::Archived] as $status) {
            $plan->forceFill(['status' => $status])->save();
            $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('id="workspace"', false);
            $this->book($plan, '11', ['2027-01-04'])->assertForbidden();
            $this->delete(route('plan-bookings.destroy', $row))->assertForbidden();
        }

        $this->assertSame([], $this->office->sent('POST', '/api/suite/bookings'));
        $this->assertSame([], $this->office->sent('DELETE', '/api/suite/bookings'));
        $this->assertSame([], $this->office->sent('GET', '/api/suite/bookings/availability'));
        $this->assertTrue($row->refresh()->isActive());
    }

    public function test_single_sign_on_keeps_the_tokens_in_the_session_only_and_signing_out_drops_them(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com', 'locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        // The sessions are stored encrypted on the server.
        $this->assertTrue((bool) config('session.encrypt'));
        $this->assertSame('json', config('session.serialization'));

        // Signed in with a password: there is no token, so the page asks to sign in again.
        $this->actingAs($supervisor);
        $page = $this->get(route('plans.show', $plan))->assertOk();
        $page->assertSee('To book from Office Booking, sign in again with single sign-on.')->assertDontSee('Show free');
        $page->assertSee('href="'.e(route('oidc.login', ['next' => '/plans/'.$plan->id])).'"', false);
        // Tokens of another person in the session do not count.
        $this->withSession([SessionTokens::SESSION_KEY => ['user' => $supervisor->id + 100, 'access' => 'access-x', 'refresh' => null, 'expires' => now()->getTimestamp() + 300]]);
        $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('Show free');
        $this->post(route('logout'));

        // Single sign-on.
        $start = $this->get('/auth/oidc/login?next='.urlencode('/plans/'.$plan->id))->assertRedirect();
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->provider->nextIdToken = $this->provider->sign(['nonce' => $query['nonce']] + $this->provider->person('sub-sanna', 'sanna@example.com', 'supervisor'));
        $name = collect($start->headers->getCookies())->first(fn ($c) => str_ends_with($c->getName(), 'oidc_pending'))->getName();
        $this->withCookie($name, (string) $start->getCookie($name)->getValue())->get('/auth/oidc/callback?code=code-1&state='.urlencode($query['state']))->assertOk();
        $this->assertAuthenticatedAs($supervisor);
        $this->assertSame(
            ['user' => $supervisor->id, 'access' => 'access-1', 'refresh' => 'refresh-1', 'expires' => now()->getTimestamp() + 300],
            session(SessionTokens::SESSION_KEY),
        );

        // Never in the page; the calls to Office Booking carry the person's own access token.
        $page = $this->search($plan)->assertOk()->assertSee('Desk 1');
        foreach (['access-1', 'refresh-1'] as $token) {
            $this->assertStringNotContainsString($token, (string) $page->getContent());
        }
        $this->assertSame(['Bearer access-1'], $this->headerOf($this->office->requests[0], 'Authorization'));

        // Signing out discards them with the session.
        $this->post(route('logout'))->assertRedirect();
        $this->assertNull(session(SessionTokens::SESSION_KEY));
        $this->assertGuest();
    }

    public function test_an_expiring_access_token_is_refreshed_once_and_a_failed_refresh_asks_to_sign_in_again(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);

        // Expires within 30 seconds: refreshed with the client's credentials before the call.
        $this->withTokens($supervisor, 20);
        $this->search($plan)->assertOk()->assertSee('Desk 1');
        $this->assertSame(1, $this->provider->refreshes);
        $refresh = $this->provider->tokenRequests[0];
        $this->assertSame(['refresh_token', 'refresh-1'], [$refresh['grant_type'], $refresh['refresh_token']]);
        $this->assertSame('Basic '.base64_encode(self::CLIENT_ID.':test-secret'), $refresh->header('Authorization')[0]);
        $this->assertSame(['Bearer access-2'], $this->headerOf($this->office->requests[0], 'Authorization'));
        $tokens = session(SessionTokens::SESSION_KEY);
        $this->assertSame(['access-2', 'refresh-2'], [$tokens['access'], $tokens['refresh']]);

        // Not again while it is valid.
        $this->search($plan)->assertOk();
        $this->assertSame(1, $this->provider->refreshes);

        // A request of the same session that still had the old tokens takes the ones the first request got, instead of
        // refreshing again.
        $this->withSession([SessionTokens::SESSION_KEY => ['user' => $supervisor->id, 'access' => 'access-1', 'refresh' => 'refresh-1', 'expires' => now()->getTimestamp() + 20]]);
        $this->search($plan)->assertOk()->assertSee('Desk 1');
        $this->assertSame(1, $this->provider->refreshes);
        $this->assertSame(['Bearer access-2'], $this->headerOf($this->office->requests[array_key_last($this->office->requests)], 'Authorization'));

        // The provider refuses the refresh token: sign in again, and Office Booking is not called.
        $calls = count($this->office->requests);
        $this->provider->refuseRefresh = true;
        $this->withSession([SessionTokens::SESSION_KEY => ['user' => $supervisor->id, 'access' => 'access-9', 'refresh' => 'refresh-9', 'expires' => now()->getTimestamp() + 10]]);
        $page = $this->search($plan)->assertOk();
        $page->assertSee('Your sign-in for Office Booking has expired. Sign in again with single sign-on.');
        $page->assertSee(e(route('oidc.login', ['next' => '/plans/'.$plan->id.'?workspace_type=desk&workspace_from=2027-01-04&workspace_days=3'])), false);
        $this->assertCount($calls, $this->office->requests);

        // An expired token without a refresh token: the same.
        $this->withSession([SessionTokens::SESSION_KEY => ['user' => $supervisor->id, 'access' => 'access-9', 'refresh' => null, 'expires' => now()->getTimestamp() - 5]]);
        $this->search($plan)->assertOk()->assertSee('Your sign-in for Office Booking has expired.');
        $this->book($plan, '11', ['2027-01-04'])->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSee('Your sign-in for Office Booking has expired.');
        $this->assertCount($calls, $this->office->requests);
    }

    public function test_show_free_lists_what_is_free_on_every_chosen_day_and_the_days_the_office_is_closed(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);

        // The form suggests the start date, three working days and a desk.
        $form = $this->get(route('plans.show', $plan))->assertOk();
        $form->assertSee('name="workspace_from" value="2027-01-04"', false)->assertSee('name="workspace_days" value="3"', false);
        $form->assertSee('value="desk" checked', false);
        $this->assertSame([], $this->office->requests, 'Nothing is asked before the form is sent.');

        $this->office->taken['2027-01-05'] = ['12'];
        $this->office->closed = ['2027-01-06'];
        $page = $this->search($plan)->assertOk();

        $asked = $this->office->sent('GET', '/api/suite/bookings/availability');
        $this->assertCount(3, $asked);
        $queries = array_map(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return $query;
        }, $asked);
        $this->assertEqualsCanonicalizing([
            ['date' => '2027-01-04', 'type' => 'desk'], ['date' => '2027-01-05', 'type' => 'desk'], ['date' => '2027-01-06', 'type' => 'desk'],
        ], $queries);
        $this->assertSame(['en'], $this->headerOf($asked[0], 'Accept-Language'));
        $this->assertStringStartsWith(FakeOfficeBooking::URL.'/api/suite/bookings/availability?', $asked[0]->url());

        // Desk 2 is taken on the second day, and the office is closed on the third.
        $page->assertSee('Free on every chosen day (4 Jan 2027, 5 Jan 2027)');
        $page->assertSee('Desk 1')->assertSee('Desk 3')->assertSee('Quiet room · for 1')->assertDontSee('Desk 2');
        $page->assertSee('The office is closed on 6 Jan 2027. Those days are not booked.');
        $page->assertSee('name="dates[]" value="2027-01-04"', false)->assertSee('name="dates[]" value="2027-01-05"', false)->assertDontSee('name="dates[]" value="2027-01-06"', false);
        $page->assertSee('id="workspace-results" tabindex="-1" data-focus-target', false)->assertSee('aria-live="polite"', false);

        // A first day on a weekend moves to Monday.
        $this->office->requests = [];
        $this->search($plan, 'desk', '2027-01-09', 2)->assertOk();
        $dates = array_map(fn (Request $r) => parse_url($r->url(), PHP_URL_QUERY), $this->office->requests);
        sort($dates);
        $this->assertSame(['date=2027-01-11&type=desk', 'date=2027-01-12&type=desk'], $dates);

        // Rooms, with their size.
        $this->search($plan, 'room', '2027-01-04', 1)->assertOk()->assertSee('Meeting room Aalto')->assertSee('2nd floor · for 8')->assertDontSee('Desk 1');

        // Nothing free, or the office closed on every day.
        $this->office->taken['2027-01-07'] = ['11', '12', '13'];
        $this->search($plan, 'desk', '2027-01-07', 1)->assertOk()->assertSee('No desk is free on every chosen day (7 Jan 2027). Try other days or a room.');
        $this->search($plan, 'desk', '2027-01-06', 1)->assertOk()->assertSee('The office is closed on every chosen day.')->assertDontSee('Book for these days');

        // Invalid choices are told and nothing is asked.
        $this->office->requests = [];
        $this->search($plan, 'desk', '2026-12-07', 3)->assertOk()->assertSee('Choose today or a later day.')->assertSee('aria-invalid="true"', false);
        $this->search($plan, 'desk', '2027-02-30', 3)->assertOk()->assertSee('Choose today or a later day.');
        $this->search($plan, 'desk', '2027-01-04', 6)->assertOk()->assertSee('Choose 1 to 5 working days.');
        $this->search($plan, 'desk', '2027-01-04', 'x')->assertOk()->assertSee('Choose 1 to 5 working days.');
        $this->search($plan, 'shared', '2027-01-04', 3)->assertOk()->assertSee('Choose a desk or a room.');
        $this->assertSame([], $this->office->requests);

        // For an onboarding that has started, the first day suggested is today.
        $started = $this->newcomerPlan($supervisor, null, ['start_date' => '2026-12-01']);
        $this->get(route('plans.show', $started))->assertOk()->assertSee('name="workspace_from" value="2026-12-08"', false);
    }

    public function test_booking_makes_one_booking_per_day_with_its_own_idempotency_key(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);

        $this->book($plan, '11', ['2027-01-04', '2027-01-05'])->assertRedirect(route('plans.show', $plan).'#workspace-result');

        $posts = $this->office->sent('POST', '/api/suite/bookings');
        $this->assertCount(2, $posts);
        $byDate = collect($posts)->keyBy(fn (Request $r) => $r['date']);
        $first = $byDate['2027-01-04'];
        $this->assertSame(FakeOfficeBooking::URL.'/api/suite/bookings', $first->url());
        $this->assertSame(['employee-onboarding:plan:'.$plan->id.':2027-01-04:1'], $this->headerOf($first, 'Idempotency-Key'));
        $this->assertSame(['employee-onboarding:plan:'.$plan->id.':2027-01-05:1'], $this->headerOf($byDate['2027-01-05'], 'Idempotency-Key'));
        $this->assertSame(['Bearer access-1'], $this->headerOf($first, 'Authorization'));
        $this->assertSame(['en'], $this->headerOf($first, 'Accept-Language'));
        $this->assertTrue($first->isJson());
        $this->assertSame([
            'resource' => '11',
            'date' => '2027-01-04',
            'title' => 'Desk for Nora Newcomer',
            'notes' => 'Booked in Employee Onboarding for the first working days of Nora Newcomer (onboarding plan).',
            'private' => false,
            'source' => ['app' => 'employee-onboarding', 'title' => 'Nora Newcomer onboarding', 'url' => FakeOidcProvider::BASE_URL.'/plans/'.$plan->id],
        ], $first->data());

        $rows = PlanBooking::query()->orderBy('date')->get();
        $this->assertSame(['2027-01-04', '2027-01-05'], $rows->map(fn (PlanBooking $b) => $b->date->toDateString())->all());
        $row = $rows[0];
        $this->assertSame([$plan->id, 1, 'Desk 1', 'Open office', 'desk', 'active', $supervisor->id, FakeOfficeBooking::PUBLIC_URL.'/bookings/'.$row->booking_id], [
            $row->plan_id, $row->attempt, $row->resource_name, $row->resource_location, $row->resource_type, $row->status, $row->booked_by_id, $row->url,
        ]);
        $this->assertTrue($row->starts_at->equalTo(CarbonImmutable::parse('2027-01-04T08:00:00+02:00')));
        $this->assertTrue($row->ends_at->equalTo(CarbonImmutable::parse('2027-01-04T16:00:00+02:00')));

        $page = $this->get(route('plans.show', $plan))->assertOk();
        $page->assertSeeTextInOrder(['Booked in Office Booking:', '4 Jan 2027: Desk 1', '5 Jan 2027: Desk 1']);
        $page->assertSee('href="'.$row->url.'" target="_blank" rel="noopener noreferrer"', false)->assertSee('(opens in a new tab)');
        $page->assertSee('id="workspace-result" tabindex="-1" data-focus-target', false);

        // A day that has a booking is not booked again.
        $this->book($plan, '13', ['2027-01-04'])->assertRedirect();
        $this->assertCount(2, $this->office->sent('POST', '/api/suite/bookings'));
        $this->get(route('plans.show', $plan))->assertSeeTextInOrder(['Already booked earlier:', '4 Jan 2027: Desk 1']);

        // Cancelled, the day is booked anew with the next key.
        $this->delete(route('plan-bookings.destroy', $row))->assertRedirect(route('plans.show', $plan).'#workspace-result');
        $this->assertSame([FakeOfficeBooking::URL.'/api/suite/bookings/'.$row->booking_id], array_map(fn (Request $r) => $r->url(), $this->office->sent('DELETE', '/api/suite/bookings')));
        $this->assertSame(PlanBooking::CANCELLED, $row->refresh()->status);
        $this->get(route('plans.show', $plan))->assertSee('The booking of Desk 1 was cancelled in Office Booking.')->assertSee('Cancelled');
        $this->book($plan, '13', ['2027-01-04'])->assertRedirect();
        $again = $this->office->sent('POST', '/api/suite/bookings')[2];
        $this->assertSame(['employee-onboarding:plan:'.$plan->id.':2027-01-04:2'], $this->headerOf($again, 'Idempotency-Key'));
        $new = PlanBooking::query()->where('attempt', 2)->sole();
        $this->assertSame(['Desk 3', '2027-01-04', 'active'], [$new->resource_name, $new->date->toDateString(), $new->status]);

        // In Finnish.
        $supervisor->forceFill(['locale' => 'fi'])->save();
        $this->book($plan, '3', ['2027-01-06'], 'room')->assertRedirect();
        $room = $this->office->sent('POST', '/api/suite/bookings')[3];
        $this->assertSame(['Huone: Nora Newcomer', 'Nora Newcomer, perehdytyssuunnitelma', ['fi']], [$room['title'], $room['source']['title'], $this->headerOf($room, 'Accept-Language')]);
        $this->get(route('plans.show', $plan))->assertSeeTextInOrder(['Varattu Tilavarauksesta:', '6.1.2027: Meeting room Aalto']);

        // The plan's data for the right of access names them.
        $this->actingAs($this->admin())->get(route('plans.data', $plan))->assertOk()->assertJsonPath('plan.workspace_bookings.0.resource', 'Desk 1');
    }

    public function test_when_some_days_fail_the_booked_days_are_kept_and_the_others_can_be_tried_again(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $this->office->failures['2027-01-05'] = Http::response(['error' => 'not_bookable', 'reason' => 'booked', 'message' => 'Already booked at 8:00–16:00.'], 409);
        $this->office->failures['2027-01-06'] = Http::failedConnection();

        $this->book($plan, '11', ['2027-01-04', '2027-01-05', '2027-01-06'])->assertRedirect();

        $this->assertSame(['2027-01-04'], PlanBooking::query()->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $page = $this->get(route('plans.show', $plan))->assertOk();
        $page->assertSeeTextInOrder(['Booked in Office Booking:', '4 Jan 2027: Desk 1']);
        $page->assertSeeTextInOrder(['Not booked:', '5 Jan 2027: It is already booked then.', '6 Jan 2027: Office Booking is not reachable right now. Try again in a moment.']);
        $page->assertSee('The days that were booked are kept.');
        $page->assertSee('name="dates[]" value="2027-01-05"', false)->assertSee('name="dates[]" value="2027-01-06"', false)->assertSee('Try again');

        // Trying again books the days that failed.
        $this->office->failures = [];
        $this->book($plan, '11', ['2027-01-05', '2027-01-06'])->assertRedirect();
        $this->assertSame(3, PlanBooking::query()->where('status', 'active')->count());
        $this->assertSame(1, (int) PlanBooking::query()->max('attempt'));

        // What Office Booking says is shown, as plain text.
        $cases = [
            'a reason of its own' => [Http::response(['error' => 'not_bookable', 'reason' => 'renovation', 'message' => '<b>Closed for renovation</b>'], 409), '&lt;b&gt;Closed for renovation&lt;/b&gt;'],
            'a rule' => [Http::response(['error' => 'not_bookable', 'reason' => 'too_far_ahead', 'message' => 'Too far.'], 409), 'The day is too far ahead to book.'],
            'a validation error' => [Http::response(['error' => 'validation', 'message' => 'The title is too long.'], 400), 'Office Booking did not accept the booking: The title is too long.'],
            'the key reused' => [Http::response(['error' => 'idempotency_key_reused', 'message' => 'Reused.'], 422), 'A booking for this day was already started with other choices.'],
            'an unknown resource' => [Http::response(['error' => 'not_found', 'message' => 'Not found.'], 404), 'Office Booking no longer has this desk or room.'],
            'no access' => [Http::response(['error' => 'forbidden', 'message' => 'No.'], 403), 'You have no access to booking in Office Booking.'],
        ];
        foreach ($cases as $case => [$answer, $text]) {
            $this->office->failures['2027-01-07'] = $answer;
            $this->book($plan, '11', ['2027-01-07'])->assertRedirect();
            $this->get(route('plans.show', $plan))->assertSee($text, false)->assertSee('Try again');
            $this->assertSame(0, PlanBooking::query()->where('date', '2027-01-07')->count(), $case);
        }

        // Signed out at Office Booking: sign in again instead of trying again.
        $this->office->failures['2027-01-07'] = Http::response(['message' => 'Unauthenticated.'], 401);
        $this->book($plan, '11', ['2027-01-07'])->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSee('Your sign-in for Office Booking has expired.')
            ->assertSee(e(route('oidc.login', ['next' => '/plans/'.$plan->id])), false)->assertDontSee('name="dates[]" value="2027-01-07"', false);

        // The form is checked.
        $this->book($plan, 'has space', ['2027-01-07'])->assertSessionHasErrors('resource');
        $this->book($plan, '11', ['2026-12-01'])->assertSessionHasErrors('dates.0');
        $this->book($plan, '11', ['2027-01-07', '2027-01-07'])->assertSessionHasErrors('dates.0');
        $this->book($plan, '11', ['2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08', '2027-01-11'])->assertSessionHasErrors('dates');
        $this->post(route('plans.bookings.store', $plan), ['type' => 'shared', 'resource' => '11', 'dates' => ['2027-01-07']])->assertSessionHasErrors('type');
    }

    public function test_each_failure_of_the_availability_has_its_own_message(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $unreachable = 'Office Booking is not reachable right now. Try again in a moment.';

        $cases = [
            'sign in again' => [fn () => Http::response(['message' => 'Unauthenticated.'], 401), 'Your sign-in for Office Booking has expired. Sign in again with single sign-on.'],
            'no access there' => [fn () => Http::response(['message' => 'no access'], 403), 'You have no access to booking in Office Booking.'],
            'not offered (404)' => [fn () => Http::response(['message' => 'Not Found'], 404), 'The installed version of Office Booking does not offer booking from other apps.'],
            'not offered (405)' => [fn () => Http::response('', 405), 'The installed version of Office Booking does not offer booking from other apps.'],
            'a server error' => [fn () => Http::response('', 500), $unreachable],
            'unavailable' => [fn () => Http::response('', 503), $unreachable],
            'a redirect' => [fn () => Http::response('', 302, ['Location' => FakeOfficeBooking::URL.'/login']), $unreachable],
            'no connection' => [fn () => Http::failedConnection(), $unreachable],
        ];
        foreach ($cases as $case => [$answer, $text]) {
            $this->office->requests = [];
            $this->office->override = fn (Request $r) => $answer();
            $page = $this->search($plan, 'desk', '2027-01-04', 1)->assertOk();
            $page->assertSee($text)->assertDontSee('Book for these days');
            $this->assertCount(1, $this->office->requests, $case.': redirects are not followed');
            if ($case === 'sign in again') {
                $page->assertSee('/auth/oidc/login?next=', false);
            } else {
                $page->assertSee('>Try again</a>', false);
            }
        }

        // One failed day of several is enough to tell it.
        $this->office->override = fn (Request $r) => str_contains($r->url(), '2027-01-05') ? Http::response('', 500) : null;
        $this->search($plan)->assertOk()->assertSee($unreachable)->assertDontSee('Desk 1');
    }

    public function test_answers_of_office_booking_are_not_trusted(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $unreadable = 'Office Booking gave an answer that could not be read.';
        $resource = ['id' => '11', 'name' => 'Desk 1', 'type' => 'desk', 'location' => null, 'capacity' => null, 'available' => true, 'reason' => null, 'message' => null];
        $answer = fn (array $change) => array_replace(['contract' => 1, 'app' => 'office-booking', 'start' => '2027-01-04T08:00:00+02:00', 'end' => '2027-01-04T16:00:00+02:00', 'resources' => [$resource]], $change);

        $cases = [
            'another contract' => $answer(['contract' => 2]),
            'another app' => $answer(['app' => 'other-app']),
            'no resources' => $answer(['resources' => 'none']),
            'too many resources' => $answer(['resources' => array_fill(0, 201, $resource)]),
            'an invalid id' => $answer(['resources' => [['id' => 'has space'] + $resource]]),
            'a long name' => $answer(['resources' => [['name' => str_repeat('n', 151)] + $resource]]),
            'an unknown type' => $answer(['resources' => [['type' => 'car'] + $resource]]),
            'capacity as text' => $answer(['resources' => [['capacity' => '8'] + $resource]]),
            'available as text' => $answer(['resources' => [['available' => 'yes'] + $resource]]),
            'an invalid time' => $answer(['start' => 'tomorrow']),
        ];
        foreach ($cases as $case => $json) {
            $this->office->override = fn (Request $r) => Http::response($json);
            $this->search($plan, 'desk', '2027-01-04', 1)->assertOk()->assertSee($unreadable)->assertDontSee('Book for these days');
        }
        $this->office->override = fn (Request $r) => Http::response('<html>Hello</html>', 200);
        $this->search($plan, 'desk', '2027-01-04', 1)->assertOk()->assertSee($unreadable);

        // Text is shown escaped.
        $this->office->override = fn (Request $r) => Http::response($answer(['resources' => [['name' => '<script>alert(1)</script>', 'location' => '<i>Floor</i>'] + $resource]]));
        $this->search($plan, 'desk', '2027-01-04', 1)->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)', false)
            ->assertSee('&lt;i&gt;Floor&lt;/i&gt;', false);

        // A booking: a link that is not http or https is not kept, and a wrong answer is not stored.
        $booking = ['id' => '501', 'version' => 1, 'status' => 'active', 'title' => 'Desk', 'start' => '2027-01-04T08:00:00+02:00', 'end' => '2027-01-04T16:00:00+02:00',
            'resource' => ['id' => '11', 'name' => '<b>Desk 1</b>', 'type' => 'desk', 'location' => null], 'url' => 'javascript:alert(1)'];
        $this->office->override = fn (Request $r) => $r->method() === 'POST' ? Http::response(['contract' => 1, 'app' => 'office-booking', 'booking' => $booking], 201) : null;
        $this->book($plan, '11', ['2027-01-04'])->assertRedirect();
        $row = PlanBooking::query()->sole();
        $this->assertSame(['501', null, '<b>Desk 1</b>'], [$row->booking_id, $row->url, $row->resource_name]);
        $page = $this->get(route('plans.show', $plan))->assertOk()->assertDontSee('javascript:', false)->assertDontSee('Open in Office Booking');
        $page->assertSee('&lt;b&gt;Desk 1&lt;/b&gt;', false);

        $this->office->override = fn (Request $r) => $r->method() === 'POST' ? Http::response(['contract' => 1, 'app' => 'other-app', 'booking' => ['id' => '502'] + $booking], 201) : null;
        $this->book($plan, '11', ['2027-01-05'])->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSeeText('5 Jan 2027: '.$unreadable);
        $this->assertSame(1, PlanBooking::query()->count());
    }

    public function test_cancelling_tells_what_happened(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $admin = $this->admin(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $this->book($plan, '11', ['2027-01-04', '2027-01-05'])->assertRedirect();
        [$first, $second] = PlanBooking::query()->orderBy('date')->get()->all();

        // Refused or not reachable: the booking stays, and can be cancelled again.
        foreach ([[Http::response(['error' => 'forbidden', 'message' => 'No.'], 403), 'The booking was not cancelled. You have no access to booking in Office Booking.'],
            [Http::response('', 500), 'The booking was not cancelled. Office Booking is not reachable right now.']] as [$answer, $text]) {
            $this->office->override = fn (Request $r) => $r->method() === 'DELETE' ? $answer : null;
            $this->delete(route('plan-bookings.destroy', $first))->assertRedirect();
            $this->get(route('plans.show', $plan))->assertSee($text)->assertSee('>Cancel<', false);
            $this->assertTrue($first->refresh()->isActive());
        }

        // Gone from Office Booking: the person's own booking is no longer active.
        $this->office->override = fn (Request $r) => $r->method() === 'DELETE' ? Http::response(['error' => 'not_found', 'message' => 'Not found.'], 404) : null;
        $this->delete(route('plan-bookings.destroy', $first))->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSee('The booking of Desk 1 is no longer in Office Booking.');
        $this->assertFalse($first->refresh()->isActive());

        // Another person's booking that Office Booking does not show to this person stays.
        $this->actingAs($admin);
        $this->withTokens($admin);
        $this->delete(route('plan-bookings.destroy', $second))->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSee('Office Booking does not show this booking to you: the person who booked it can cancel it.');
        $this->assertTrue($second->refresh()->isActive());

        // A cancelled booking is not sent again; without a token, sign in again.
        $calls = count($this->office->sent('DELETE', '/api/suite/bookings'));
        $this->delete(route('plan-bookings.destroy', $first))->assertRedirect();
        $this->assertCount($calls, $this->office->sent('DELETE', '/api/suite/bookings'));
        $this->withSession([SessionTokens::SESSION_KEY => null]);
        $this->delete(route('plan-bookings.destroy', $second))->assertRedirect();
        $this->get(route('plans.show', $plan))->assertSee('Your sign-in for Office Booking has expired.');
        $this->assertCount($calls, $this->office->sent('DELETE', '/api/suite/bookings'));
    }

    public function test_the_page_shows_a_booking_cancelled_in_office_booking(): void
    {
        $this->enable();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->actingAs($supervisor);
        $this->withTokens($supervisor);
        $this->book($plan, '11', ['2027-01-04'])->assertRedirect();
        $row = PlanBooking::query()->sole();
        $show = fn () => $this->office->sent('GET', '/api/suite/bookings/'.$row->booking_id);

        $this->get(route('plans.show', $plan))->assertOk();
        $this->assertCount(1, $show());

        // Cancelled in Office Booking: seen at most a minute later.
        $this->office->bookings[$row->booking_id]['status'] = 'cancelled';
        $this->get(route('plans.show', $plan))->assertOk();
        $this->assertCount(1, $show());
        $this->assertTrue($row->refresh()->isActive());
        $this->travel(2)->minutes();
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('Cancelled')->assertDontSee('>Cancel<', false);
        $this->assertCount(2, $show());
        $this->assertFalse($row->refresh()->isActive());

        // When Office Booking cannot tell, nothing changes.
        $this->travel(2)->minutes();
        $this->book($plan, '13', ['2027-01-04'])->assertRedirect();
        $this->assertSame(1, PlanBooking::query()->where('status', 'active')->count());
        $this->office->override = fn (Request $r) => $r->method() === 'GET' ? Http::response('', 500) : null;
        $this->travel(2)->minutes();
        $this->get(route('plans.show', $plan))->assertOk();
        $this->assertSame(1, PlanBooking::query()->where('status', 'active')->count());
    }
}
