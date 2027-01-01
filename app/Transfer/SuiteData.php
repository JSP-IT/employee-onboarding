<?php

namespace App\Transfer;

use App\Demo\SuiteDemo;
use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Enums\UserRole;
use App\Models\PlanDocument;
use App\Models\User;
use App\Onboarding\WorkingDays;

/**
 * What Employee Onboarding's suite export holds (see SuiteExport and SuiteImport): the settings, the templates with
 * their stages and tasks, and the onboarding plans with their stages and tasks, including completions, confirmations
 * and the tasks that other suite apps sent (with their source and idempotency key), the desks and rooms booked from
 * Office Booking for the newcomers' first days, and the newcomers' expiring documents added to Document Expiry Tracker.
 */
final class SuiteData
{
    public const FORMAT = 'employee-onboarding-suite-export';

    /** The newest format version; the import reads every version up to it. */
    public const FORMAT_VERSION = 1;

    public function __construct(private readonly SuiteDemo $demo) {}

    /**
     * The exported tables, each after the tables it refers to.
     *
     * @return list<Table>
     */
    public static function tables(): array
    {
        $timestamps = ['created_at' => '?datetime', 'updated_at' => '?datetime'];
        $task = [
            'title' => 'string:200',
            'instructions' => '?text:5000',
            'resource_url' => '?url:500',
            'kind' => 'enum:'.TaskKind::class,
            'responsible' => 'enum:'.Responsible::class,
            // Null with `user`: the person was removed.
            'responsible_user_id' => '?user',
        ];
        $stage = ['name' => 'string:150', 'description' => '?text:1000', 'position' => 'int:0:2147483647'];

        return [
            new Table('templates', 'templates', [
                'name' => 'string:150',
                'description' => '?text:2000',
                'is_active' => 'bool',
                'created_by_id' => '?user',
                ...$timestamps,
            ]),
            new Table('templateStages', 'template_stages', ['template_id' => 'ref:templates', ...$stage, ...$timestamps]),
            new Table('templateTasks', 'template_tasks', [
                'template_stage_id' => 'ref:templateStages',
                ...$task,
                'due_offset' => 'int:'.WorkingDays::MIN_OFFSET.':'.WorkingDays::MAX_OFFSET,
                'duration_minutes' => '?int:1:1440',
                'requires_confirmation' => 'bool',
                ...$timestamps,
            ], links: ['resource_url']),
            new Table('plans', 'plans', [
                'employee_name' => 'string:150',
                'employee_user_id' => '?user',
                'job_title' => '?text:150',
                'team' => '?text:150',
                'start_date' => 'date',
                'supervisor_id' => '?user',
                'welcome_message' => '?text:2000',
                'status' => 'enum:'.PlanStatus::class,
                'completed_at' => '?datetime',
                'archived_at' => '?datetime',
                'created_by_id' => '?user',
                // The person of Staff Manager that the plan was made for. Older exports do not have them.
                'source_app' => '?string:40',
                'source_id' => '?string:80',
                'source_url' => '?url:500',
                ...$timestamps,
            ], links: ['source_url'], unique: [['source_app', 'source_id']]),
            new Table('planStages', 'plan_stages', ['plan_id' => 'ref:plans', ...$stage, ...$timestamps]),
            new Table('planTasks', 'plan_tasks', [
                'plan_id' => 'ref:plans',
                'plan_stage_id' => 'ref:planStages',
                ...$task,
                'due_date' => 'date',
                'scheduled_at' => '?datetime',
                'location' => '?text:200',
                'duration_minutes' => '?int:1:1440',
                'requires_confirmation' => 'bool',
                'completed_at' => '?datetime',
                'completed_by_id' => '?user',
                'completion_note' => '?text:500',
                'confirmed_at' => '?datetime',
                'confirmed_by_id' => '?user',
                // A task sent from another suite app (POST /api/suite/tasks), and the sender's idempotency key.
                'source_app' => '?string:40',
                'source_title' => '?text:200',
                'source_url' => '?url:500',
                'idempotency_key' => '?string:80',
                'idempotency_user_id' => '?user',
                ...$timestamps,
            ], links: ['resource_url', 'source_url'], unique: [['idempotency_user_id', 'idempotency_key']]),
            // Desks and rooms booked from Office Booking for a newcomer's first days, with the booking's address there.
            new Table('planBookings', 'plan_bookings', [
                'plan_id' => 'ref:plans',
                'date' => 'date',
                'attempt' => 'int:1:65535',
                'booking_id' => 'string:80',
                'resource_name' => 'string:150',
                'resource_location' => '?text:150',
                'resource_type' => 'in:desk:room',
                'starts_at' => '?datetime',
                'ends_at' => '?datetime',
                'status' => 'in:active:cancelled',
                'url' => '?url:500',
                'booked_by_id' => '?user',
                ...$timestamps,
            ], links: ['url'], unique: [['plan_id', 'date', 'attempt']]),
            // A newcomer's expiring documents added to Document Expiry Tracker, with the document's address there and
            // the idempotency key that added it.
            new Table('planDocuments', 'plan_documents', [
                'plan_id' => 'ref:plans',
                'app' => 'string:40',
                'document_id' => 'string:80',
                'title' => 'string:200',
                'url' => '?url:500',
                'status' => '?in:'.implode(':', PlanDocument::STATUSES),
                'expiry_on' => '?date',
                'renewed_on' => '?date',
                'idempotency_key' => '?string:80',
                'added_by_id' => '?user',
                'added_at' => 'datetime',
                ...$timestamps,
            ], links: ['url'], unique: [['plan_id', 'app', 'document_id'], ['idempotency_key']]),
        ];
    }

    /** The shared settings (the single settings row), exported as one object. */
    public static function settings(): Table
    {
        return new Table('settings', 'settings', [
            'organization_name' => '?text:200',
            'due_soon_days' => 'int:0:30',
            'retention_months' => 'int:0:120',
            // The last run of the deletion of archived plans after the retention period.
            'last_purge_at' => '?datetime',
        ]);
    }

    /**
     * The personal settings of each user, exported as the user's `prefs`.
     *
     * @return array<string, string>
     */
    public static function prefs(): array
    {
        return ['locale' => '?in:'.implode(':', config('app.supported_locales'))];
    }

    /** The role of a user that the import creates: the least privileged one. Single sign-on gives the real one. */
    public static function newUserRole(): UserRole
    {
        return UserRole::Employee;
    }

    /** Removes the example data, exactly as DELETE /api/suite/demo by the importing administrator does. */
    public function removeDemo(User $caller): void
    {
        $this->demo->remove($caller);
    }

    /**
     * An exported record (database columns) after its references to example data were cleared, completed as removing
     * the example data would leave it: a task of an example person goes to the plan's supervisor, and the settings
     * lose an organisation name that the example data filled in.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $original  The row as it is stored.
     * @return array<string, mixed>
     */
    public static function tidy(string $key, array $row, array $original): array
    {
        if (in_array($key, ['templateTasks', 'planTasks'], true) && $row['responsible'] === Responsible::User->value
            && $original['responsible_user_id'] !== null && $row['responsible_user_id'] === null) {
            $row['responsible'] = Responsible::Supervisor->value;
        }
        if ($key === 'settings' && (bool) $row['demo']) {
            $row['organization_name'] = null;
        }

        return $row;
    }

    /**
     * What the application's own validation would refuse in an imported record (database columns), or null.
     *
     * @param  array<string, mixed>  $row
     */
    public static function problem(string $key, array $row): ?string
    {
        $range = fn (string $date) => $date > '2000-01-01' && $date < '2100-01-01';

        return match (true) {
            $key === 'plans' && ! $range($row['start_date']) => 'startDate is out of range',
            $key === 'planTasks' && ! $range($row['due_date']) => 'dueDate is out of range',
            $key === 'planTasks' && $row['source_app'] !== null && preg_match('/^[a-z0-9-]{1,40}$/', $row['source_app']) !== 1 => 'sourceApp is not an app id',
            $key === 'planTasks' && $row['idempotency_key'] !== null && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $row['idempotency_key']) !== 1 => 'idempotencyKey is not valid',
            $key === 'planBookings' && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $row['booking_id']) !== 1 => 'bookingId is not valid',
            $key === 'planDocuments' && preg_match('/^[a-z0-9-]{1,40}$/', $row['app']) !== 1 => 'app is not an app id',
            $key === 'planDocuments' && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $row['document_id']) !== 1 => 'documentId is not valid',
            $key === 'planDocuments' && $row['idempotency_key'] !== null && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $row['idempotency_key']) !== 1 => 'idempotencyKey is not valid',
            default => null,
        };
    }

    /**
     * What the application would refuse in the records together, or null: a plan task belongs to a stage of its own
     * plan.
     *
     * @param  array<string, list<array<string, mixed>>>  $tables
     */
    public static function problems(array $tables): ?string
    {
        $plans = array_column($tables['planStages'], 'plan_id', 'id');
        foreach ($tables['planTasks'] as $task) {
            if ($plans[$task['plan_stage_id']] !== $task['plan_id']) {
                return 'data.planTasks id '.$task['id'].': planStageId '.$task['plan_stage_id'].' is a stage of another plan';
            }
        }

        return null;
    }

    /** After the import: nothing is calculated from the imported records. */
    public static function imported(): void {}
}
