<?php

namespace App\Demo;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\PlanBooking;
use App\Models\PlanDocument;
use App\Models\PlanStage;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\Template;
use App\Models\TemplateStage;
use App\Models\TemplateTask;
use App\Models\User;
use App\Onboarding\PlanBuilder;
use App\Onboarding\TaskCompletion;
use App\Onboarding\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The example data that JSP-IT Business Suite adds for trying the suite (POST /api/suite/demo) and removes again
 * (DELETE): the five example templates and ten onboarding plans of a small Finnish company, with five fictitious
 * people who cannot sign in. Every row it adds has `demo` set, and only those rows are removed. The administrator
 * who adds the data supervises some of the plans and is responsible for some of the tasks, so their own numbers and
 * their feed have something in them. The dates are relative to today in the requested time zone.
 */
final class SuiteDemo
{
    /** What SuiteDemoLinks finds the records by that are linked with other apps. */
    public const NEWCOMER = 'Antti Laine';

    public const SAFETY_CARD_ID = 'document-demo-1';

    /** The tables with example rows, in the order they are removed. */
    private const TABLES = ['plan_documents', 'plan_tasks', 'plan_stages', 'plans', 'template_tasks', 'template_stages', 'templates', 'users'];

    /** The number of example rows stored now (0 when there is no example data). */
    public static function count(): int
    {
        $count = 0;
        foreach (self::TABLES as $table) {
            $count += DB::table($table)->where('demo', true)->count();
        }

        return $count + DB::table('settings')->where('demo', true)->count();
    }

    /** Replaces any example data with a fresh set in the language $locale, with dates relative to today in $zone. */
    public function add(User $admin, string $locale, string $zone): void
    {
        DB::transaction(function () use ($admin, $locale, $zone) {
            $this->removeAll($admin);
            $this->create($admin, SampleContent::in($locale), $locale, $zone);
        });
    }

    /** Removes the example data and nothing else. */
    public function remove(User $admin): void
    {
        DB::transaction(fn () => $this->removeAll($admin));
    }

    /**
     * Real data that refers to the example data is kept and let go of it the way the application does when a user is
     * deleted: the plans that an example person supervises move to the administrator who removes the example data,
     * the tasks they are responsible for move to the plan's supervisor (in templates: to the supervisor of each
     * plan), and completions, confirmations and authorship no longer name them. A real plan of an example person
     * stays, without the link to their account. Rows added to an example plan or template go with it, as when it is
     * deleted.
     */
    private function removeAll(User $admin): void
    {
        $people = User::query()->where('demo', true)->pluck('id')->all();
        if ($people !== []) {
            Plan::query()->where('demo', false)->whereIn('supervisor_id', $people)->update(['supervisor_id' => $admin->id]);
            Plan::query()->where('demo', false)->whereIn('employee_user_id', $people)->update(['employee_user_id' => null]);
            Plan::query()->where('demo', false)->whereIn('created_by_id', $people)->update(['created_by_id' => null]);
            Template::query()->where('demo', false)->whereIn('created_by_id', $people)->update(['created_by_id' => null]);
            foreach ([PlanTask::query(), TemplateTask::query()] as $tasks) {
                (clone $tasks)->where('demo', false)->where('responsible', Responsible::User->value)->whereIn('responsible_user_id', $people)
                    ->update(['responsible' => Responsible::Supervisor->value, 'responsible_user_id' => null]);
            }
            PlanTask::query()->where('demo', false)->whereIn('completed_by_id', $people)->update(['completed_by_id' => null]);
            PlanTask::query()->where('demo', false)->whereIn('confirmed_by_id', $people)->update(['confirmed_by_id' => null]);
            PlanDocument::query()->where('demo', false)->whereIn('added_by_id', $people)->update(['added_by_id' => null]);
            DB::table('sessions')->whereIn('user_id', $people)->delete();
        }

        $plans = Plan::query()->where('demo', true)->pluck('id')->all();
        $templates = Template::query()->where('demo', true)->pluck('id')->all();
        PlanBooking::query()->whereIn('plan_id', $plans)->delete();
        PlanDocument::query()->where('demo', true)->orWhereIn('plan_id', $plans)->delete();
        PlanTask::query()->where('demo', true)->orWhereIn('plan_id', $plans)->delete();
        PlanStage::query()->where('demo', true)->orWhereIn('plan_id', $plans)->delete();
        Plan::query()->whereIn('id', $plans)->delete();
        $stages = TemplateStage::query()->where('demo', true)->orWhereIn('template_id', $templates)->pluck('id')->all();
        TemplateTask::query()->where('demo', true)->orWhereIn('template_stage_id', $stages)->delete();
        TemplateStage::query()->whereIn('id', $stages)->delete();
        Template::query()->whereIn('id', $templates)->delete();
        User::query()->whereIn('id', $people)->delete();

        Setting::query()->where('demo', true)->update(['organization_name' => null, 'demo' => false]);
    }

    private function create(User $admin, SampleContent $c, string $locale, string $zone): void
    {
        $date = CarbonImmutable::now($zone)->toDateString();
        // Plan dates are calendar dates; $today is today's date in $zone as the application's dates are read.
        $today = CarbonImmutable::parse($date);
        $now = CarbonImmutable::now();
        // Earlier today in $zone: never before the start of the day, never after now.
        $earlier = fn (int $minutes) => $now->subMinutes($minutes)->max(SampleContent::at($date, '00:00', $zone));

        $settings = Setting::current();
        if (blank($settings->organization_name)) {
            $settings->forceFill(['organization_name' => $c->t('Esimerkki Oy', 'Example Ltd'), 'demo' => true])->save();
        }

        $people = [
            'supervisor' => $this->person('Maija Virtanen', 'maija.virtanen', UserRole::Supervisor, $locale),
            'lead' => $this->person('Juha Nieminen', 'juha.nieminen', UserRole::Supervisor, $locale),
            'it' => $this->person('Timo Korhonen', 'timo.korhonen', UserRole::Employee, $locale),
            'veera' => $this->person('Veera Lahtinen', 'veera.lahtinen', UserRole::Employee, $locale),
            'antti' => $this->person(self::NEWCOMER, 'antti.laine', UserRole::Employee, $locale),
        ];

        // The administrator gives the company introduction sessions (the templates' "admin" tasks).
        $templates = [];
        foreach ($c->templates() as $key => $definition) {
            $templates[$key] = $c->createTemplate($definition, ['admin' => $admin, 'it' => $people['it']], $admin);
        }

        $builder = new PlanBuilder;
        $plans = [];
        $plan = function (array $attributes, array $keys, User $supervisor) use ($builder, $templates, $admin, &$plans): Plan {
            $plan = $builder->create($attributes + ['supervisor_id' => $supervisor->id], array_map(fn (string $key) => $templates[$key], $keys), $admin);
            $plans[] = $plan->id;

            return $plan;
        };
        $customerService = $c->t('Asiakaspalvelu', 'Customer service');
        $logistics = $c->t('Logistiikka', 'Logistics');
        $sales = $c->t('Myynti', 'Sales');

        // 1. Started three working days ago, supervised by the administrator: overdue work, unconfirmed tasks, a session
        // with the administrator today, and the handbook read this morning.
        $veera = $plan([
            'employee_name' => $people['veera']->name,
            'employee_user_id' => $people['veera']->id,
            'job_title' => $c->t('Asiakaspalveluasiantuntija', 'Customer service specialist'),
            'team' => $customerService,
            'start_date' => WorkingDays::shift($today, -3),
            'welcome_message' => $c->t(
                'Tervetuloa Esimerkki Oy:hyn! Ensimmäiset viikot on tarkoitettu oppimiseen, joten kysy rohkeasti. Työkaverisi Maija auttaa arjen asioissa.',
                'Welcome to Example Ltd! The first weeks are for learning, so please ask anything. Your work buddy Maija helps with everyday things.',
            ),
        ], ['first_day', 'first_week', 'it', 'safety', 'company'], $admin);
        $c->completePast($veera, $today, open: ['aup', 'checkin'], unconfirmed: ['equipment', 'first_aid']);
        $c->scheduleSessions($veera, '10:00', $zone);
        $this->task($veera, $c->title('pay'))->forceFill([
            'due_date' => $date,
            'scheduled_at' => SampleContent::at($date, '13:00', $zone),
            'location' => $c->t('Neuvotteluhuone Inari', 'Meeting room Inari'),
            'completed_at' => null, 'completed_by_id' => null,
        ])->save();
        $this->complete($this->task($veera, $c->title('goals')), $admin, $earlier(95));
        $this->complete($this->task($veera, $c->title('handbook')), $people['veera'], $earlier(40), confirm: true);

        // 2. Starts today; the warehouse lead prepared the workstation this morning.
        $antti = $plan([
            'employee_name' => $people['antti']->name,
            'employee_user_id' => $people['antti']->id,
            'job_title' => $c->t('Varastotyöntekijä', 'Warehouse operative'),
            'team' => $logistics,
            'start_date' => $today,
        ], ['first_day', 'it', 'safety'], $people['lead']);
        $c->completePast($antti, $today, open: ['workstation']);
        $c->scheduleSessions($antti, '09:00', $zone);
        $this->complete($this->task($antti, $c->title('workstation')), $people['lead'], $earlier(150));
        // His occupational safety card, followed in Document Expiry Tracker (the suite brings the link: SuiteDemoLinks).
        (new PlanDocument)->forceFill([
            'demo' => true,
            'plan_id' => $antti->id,
            'app' => 'document-expiry-tracker',
            'document_id' => self::SAFETY_CARD_ID,
            'title' => $c->t('Työturvallisuuskortti', 'Occupational safety card'),
            'status' => PlanDocument::VALID,
            'expiry_on' => $today->addYears(5)->subMonths(2),
            'added_by_id' => $people['lead']->id,
            'added_at' => $earlier(140),
            'status_checked_at' => $earlier(140),
        ])->save();

        // 3. Starts in four working days, supervised by the administrator: the welcome message is late and the team
        // is told today.
        $emilia = $plan([
            'employee_name' => 'Emilia Lehtonen',
            'job_title' => $c->t('Myyntikoordinaattori', 'Sales coordinator'),
            'team' => $sales,
            'start_date' => WorkingDays::shift($today, 4),
        ], ['first_day', 'it', 'company'], $admin);
        $c->completePast($emilia, $today, open: ['welcome']);
        $this->task($emilia, $c->title('team'))->forceFill(['due_date' => $date])->save();

        // 4. and 5. Start in three weeks and in two months.
        $plan([
            'employee_name' => 'Ville Hämäläinen',
            'job_title' => $c->t('Ohjelmistokehittäjä', 'Software developer'),
            'team' => $c->t('Tuotekehitys', 'Product development'),
            'start_date' => WorkingDays::shift($today, 15),
        ], ['first_day', 'first_week', 'it', 'company'], $people['supervisor']);
        $plan([
            'employee_name' => 'Sofia Koskinen',
            'job_title' => $c->t('Taloushallinnon asiantuntija', 'Accounting specialist'),
            'team' => $c->t('Talous', 'Finance'),
            'start_date' => WorkingDays::shift($today, 40),
        ], ['first_day', 'company'], $admin);

        // 6.–8. Completed onboardings of the past months.
        foreach ([
            ['Jari Järvinen', $c->t('Myyjä', 'Sales representative'), $sales, -70, ['first_day', 'first_week', 'company'], $admin],
            ['Noora Salminen', $c->t('Asiakaspalveluasiantuntija', 'Customer service specialist'), $customerService, -95, ['first_day', 'first_week', 'safety', 'company'], $people['supervisor']],
            ['Pekka Heinonen', $c->t('Varastotyöntekijä', 'Warehouse operative'), $logistics, -130, ['first_day', 'it', 'safety'], $people['lead']],
        ] as [$name, $job, $team, $start, $keys, $supervisor]) {
            $done = $plan(['employee_name' => $name, 'job_title' => $job, 'team' => $team, 'start_date' => WorkingDays::shift($today, $start)], $keys, $supervisor);
            $c->completePast($done, $today, all: true);
        }

        // 9. and 10. Summer employees of last year, archived.
        foreach ([['Kaisa Rantanen', $customerService, 12, 10], ['Tuomas Ahonen', $logistics, 13, 11]] as [$name, $team, $startedMonthsAgo, $archivedMonthsAgo]) {
            $summer = $plan([
                'employee_name' => $name,
                'job_title' => $c->t('Kesätyöntekijä', 'Summer employee'),
                'team' => $team,
                'start_date' => WorkingDays::shift($today->subMonths($startedMonthsAgo), 0),
            ], ['first_day', 'safety'], $people['supervisor']);
            $c->completePast($summer, $today, all: true);
            $summer->forceFill(['status' => PlanStatus::Archived, 'archived_at' => $today->subMonths($archivedMonthsAgo)->setTime(9, 0)])->save();
        }

        $this->mark(array_values(array_map(fn (Template $template) => $template->id, $templates)), $plans);
    }

    /** A fictitious person who cannot sign in: no password, no single sign-on subject and an address under .invalid. */
    private function person(string $name, string $mailbox, UserRole $role, string $locale): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $mailbox.'@demo.invalid',
            'password' => null,
            'oidc_subject' => null,
            'role' => $role,
            'locale' => $locale,
            'is_active' => true,
            'demo' => true,
        ])->save();

        return $user;
    }

    private function task(Plan $plan, string $title): PlanTask
    {
        $task = $plan->tasks()->where('title', $title)->firstOrFail();
        $task->setRelation('plan', $plan);

        return $task;
    }

    private function complete(PlanTask $task, User $by, CarbonImmutable $at, bool $confirm = false): void
    {
        $task->forceFill(['completed_at' => $at, 'completed_by_id' => $by->id]);
        if ($confirm) {
            $task->forceFill(['confirmed_at' => $at, 'confirmed_by_id' => $by->id]);
        }
        $task->save();
        TaskCompletion::refreshStatus($task->plan);
    }

    /**
     * Marks the templates and plans made just now, with their stages and tasks, as example data.
     *
     * @param  list<int>  $templates
     * @param  list<int>  $plans
     */
    private function mark(array $templates, array $plans): void
    {
        Template::query()->whereIn('id', $templates)->update(['demo' => true]);
        $stages = TemplateStage::query()->whereIn('template_id', $templates)->pluck('id')->all();
        TemplateStage::query()->whereIn('id', $stages)->update(['demo' => true]);
        TemplateTask::query()->whereIn('template_stage_id', $stages)->update(['demo' => true]);
        Plan::query()->whereIn('id', $plans)->update(['demo' => true]);
        PlanStage::query()->whereIn('plan_id', $plans)->update(['demo' => true]);
        PlanTask::query()->whereIn('plan_id', $plans)->update(['demo' => true]);
    }
}
