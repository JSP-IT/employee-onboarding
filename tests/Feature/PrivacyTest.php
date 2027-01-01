<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_exports_a_plan_as_json(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, $this->employee(['email' => 'nora@example.com']), ['team' => 'Finance']);
        $this->actingAs($supervisor)->post(route('tasks.complete', $plan->tasks()->firstOrFail()), ['completion_note' => 'Done']);

        $response = $this->actingAs($this->admin())->get(route('plans.data', $plan));

        $response->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $data = $response->json('plan');
        $this->assertSame('nora@example.com', $data['employee_account']);
        $this->assertSame('Finance', $data['team']);
        $this->assertCount(3, $data['stages'][0]['tasks']);
        $this->assertSame('Done', $data['stages'][0]['tasks'][0]['completion_note']);
    }

    public function test_users_download_their_own_data_and_administrators_anyones(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee(['email' => 'nora@example.com']);
        $this->plan($supervisor, $employee);

        $own = $this->actingAs($employee)->get(route('account.data'))->assertOk()->json();
        $this->assertSame('nora@example.com', $own['account']['email']);
        $this->assertCount(1, $own['own_onboarding_plans']);
        $this->assertArrayNotHasKey('password', $own['account']);

        $this->actingAs($employee)->get(route('users.data', $supervisor))->assertForbidden();
        $theirs = $this->actingAs($this->admin())->get(route('users.data', $supervisor))->assertOk()->json();
        $this->assertCount(1, $theirs['supervised_plans']);
    }

    public function test_an_administrator_permanently_deletes_a_plan(): void
    {
        $plan = $this->plan($this->supervisor());

        $this->actingAs($this->admin())->delete(route('plans.destroy', $plan))->assertRedirect();

        $this->assertModelMissing($plan);
        $this->assertSame(0, PlanTask::query()->count());
    }

    public function test_deleting_a_user_removes_their_plans_and_hands_over_their_work(): void
    {
        $admin = $this->admin();
        $leaving = $this->supervisor(['name' => 'Leaving Supervisor']);
        $successor = $this->supervisor();
        $employee = $this->employee();
        $ownPlan = $this->plan($this->supervisor(), $leaving);
        $supervised = $this->plan($leaving, $employee);
        $it = $this->employee();
        $withIt = $this->plan($successor, null, [], $this->template('IT', ['IT' => [['Create the account', (string) $it->id, -3]]]));
        $this->actingAs($leaving)->post(route('tasks.complete', $supervised->tasks()->where('responsible', 'supervisor')->firstOrFail()));

        $this->actingAs($admin)->delete(route('users.destroy', $leaving))->assertSessionHasErrors('new_supervisor_id');
        $this->actingAs($admin)->delete(route('users.destroy', $leaving), ['new_supervisor_id' => $employee->id])->assertSessionHasErrors('new_supervisor_id');
        $this->actingAs($admin)->delete(route('users.destroy', $leaving), ['new_supervisor_id' => $successor->id])->assertRedirect(route('users.index'));

        $this->assertModelMissing($leaving);
        $this->assertModelMissing($ownPlan);
        $this->assertSame($successor->id, $supervised->fresh()->supervisor_id);
        $completed = $supervised->tasks()->whereNotNull('completed_at')->sole();
        $this->assertNull($completed->completed_by_id, 'the completion keeps its date without the name');

        $this->actingAs($admin)->delete(route('users.destroy', $it))->assertRedirect();
        $task = $withIt->tasks()->sole();
        $this->assertSame(Responsible::Supervisor, $task->responsible);
        $this->assertNull($task->responsible_user_id);
    }

    public function test_administrators_cannot_delete_themselves(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('users.destroy', $admin))->assertSessionHasErrors('delete');
        $this->assertModelExists($admin);
    }

    public function test_archived_plans_are_deleted_after_the_retention_period(): void
    {
        $this->travelTo('2026-12-05 03:15');
        Setting::current()->update(['retention_months' => 12]);
        $supervisor = $this->supervisor();
        $old = $this->plan($supervisor, null, ['employee_name' => 'Old']);
        $recent = $this->plan($supervisor, null, ['employee_name' => 'Recent']);
        $active = $this->plan($supervisor, null, ['employee_name' => 'Active']);
        $old->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()->subMonths(13)])->save();
        $recent->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()->subMonths(11)])->save();

        $this->artisan('onboarding:purge-archived --dry-run')->assertSuccessful();
        $this->assertModelExists($old);

        $this->artisan('onboarding:purge-archived')->expectsOutputToContain("Deleting plan {$old->id}")->assertSuccessful();
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($active);
        $this->assertNotNull(Setting::current()->last_purge_at);

        Setting::current()->update(['retention_months' => 0]);
        $recent->forceFill(['archived_at' => now()->subYears(5)])->save();
        $this->artisan('onboarding:purge-archived')->assertSuccessful();
        $this->assertModelExists($recent);
        $this->assertSame(2, Plan::query()->count());
    }

    public function test_the_purge_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('onboarding:purge-archived')->assertSuccessful();
    }

    public function test_only_what_the_onboarding_needs_is_stored_about_the_employee(): void
    {
        $columns = Schema::getColumnListing('plans');

        $this->assertEqualsCanonicalizing([
            'id', 'employee_name', 'employee_user_id', 'job_title', 'team', 'start_date', 'supervisor_id', 'welcome_message',
            'status', 'completed_at', 'archived_at', 'created_by_id', 'created_at', 'updated_at', 'demo',
            // Which person of Staff Manager the plan is of, and nothing else of them.
            'source_app', 'source_id', 'source_url',
        ], $columns);
        $this->assertArrayNotHasKey('password', User::factory()->make()->toArray());
    }
}
