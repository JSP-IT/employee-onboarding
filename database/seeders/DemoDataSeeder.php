<?php

namespace Database\Seeders;

use App\Demo\SampleContent;
use App\Enums\PlanStatus;
use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use App\Onboarding\PlanBuilder;
use App\Onboarding\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Fictional sample data for trying the application: five users, the five example templates and four onboarding
 * plans whose dates are relative to today, so the dashboard always shows work in progress, overdue tasks and
 * confirmations. Written in Finnish or English depending on APP_LOCALE. Does nothing if templates already exist.
 */
class DemoDataSeeder extends Seeder
{
    public const PASSWORD = 'demo-password';

    private SampleContent $content;

    /** @var array<string, User> */
    private array $users = [];

    public function run(): void
    {
        if (Template::query()->exists()) {
            $this->command?->warn('Templates already exist: the demo data was not added.');

            return;
        }

        $this->content = SampleContent::in((string) config('app.locale'));
        $today = CarbonImmutable::today();

        DB::transaction(function () use ($today) {
            Setting::current()->update(['organization_name' => $this->content->t('Esimerkki Oy', 'Example Ltd')]);

            $password = Hash::make(self::PASSWORD);
            $this->users = [
                'admin' => $this->user('admin@example.com', $this->content->t('Hanna Henkilöstö', 'Helen HR'), UserRole::Admin, $password),
                'supervisor' => $this->user('supervisor@example.com', $this->content->t('Sami Esihenkilö', 'Sam Supervisor'), UserRole::Supervisor, $password),
                'lead' => $this->user('lead@example.com', $this->content->t('Liisa Tiiminvetäjä', 'Lisa Lead'), UserRole::Supervisor, $password),
                'it' => $this->user('it@example.com', $this->content->t('Iiro IT-tuki', 'Ian IT Support'), UserRole::Employee, $password),
                'employee' => $this->user('employee@example.com', $this->content->t('Emilia Esimerkki', 'Emma Example'), UserRole::Employee, $password),
            ];

            $templates = [];
            foreach ($this->content->templates() as $key => $definition) {
                $templates[$key] = $this->content->createTemplate($definition, $this->users, $this->users['admin']);
            }

            $builder = new PlanBuilder;

            // 1. Started three working days ago, with an employee account: progress, overdue work and confirmations.
            $emma = $builder->create([
                'employee_name' => $this->users['employee']->name,
                'employee_user_id' => $this->users['employee']->id,
                'job_title' => $this->content->t('Asiakaspalveluasiantuntija', 'Customer service specialist'),
                'team' => $this->content->t('Asiakaspalvelu', 'Customer service'),
                'start_date' => WorkingDays::shift($today, -3),
                'supervisor_id' => $this->users['supervisor']->id,
                'welcome_message' => $this->content->t(
                    "Tervetuloa joukkoomme! Ensimmäiset viikot on tarkoitettu oppimiseen: kysy rohkeasti, kaikki ovat aloittaneet joskus.\nTyökaverisi Pekka auttaa sinua arjen asioissa.",
                    "Welcome to the team! The first weeks are for learning, so please ask anything: everyone has been new once.\nYour work buddy Peter will help you with everyday things.",
                ),
            ], [$templates['first_day'], $templates['first_week'], $templates['it'], $templates['safety'], $templates['company']], $this->users['supervisor']);
            $this->content->completePast($emma, $today, open: ['aup'], unconfirmed: ['equipment', 'first_aid']);
            $this->content->scheduleSessions($emma, '13:00', (string) config('app.timezone'));

            // 2. Starts in eight working days; no account yet, so the supervisor records the employee's tasks.
            $oliver = $builder->create([
                'employee_name' => $this->content->t('Oskari Varasto', 'Oliver Stock'),
                'job_title' => $this->content->t('Varastotyöntekijä', 'Warehouse operative'),
                'team' => $this->content->t('Logistiikka', 'Logistics'),
                'start_date' => WorkingDays::shift($today, 8),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['it'], $templates['safety']], $this->users['supervisor']);
            $this->content->completePast($oliver, $today);

            // 3. Started four months ago and completed.
            $noah = $builder->create([
                'employee_name' => $this->content->t('Noora Kehittäjä', 'Noah Developer'),
                'job_title' => $this->content->t('Ohjelmistokehittäjä', 'Software developer'),
                'team' => $this->content->t('Tuotekehitys', 'Product development'),
                'start_date' => WorkingDays::shift($today, -85),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['first_week'], $templates['it'], $templates['company']], $this->users['supervisor']);
            $this->content->completePast($noah, $today, all: true);

            // 4. Completed last year and archived.
            $laura = $builder->create([
                'employee_name' => $this->content->t('Laura Kesätyöntekijä', 'Laura Summer'),
                'job_title' => $this->content->t('Kesätyöntekijä', 'Summer employee'),
                'team' => $this->content->t('Asiakaspalvelu', 'Customer service'),
                'start_date' => WorkingDays::shift($today->subYear(), 0),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['safety']], $this->users['supervisor']);
            $this->content->completePast($laura, $today, all: true);
            $laura->forceFill(['status' => PlanStatus::Archived, 'archived_at' => $today->subMonths(10)->setTime(9, 0)])->save();
        });
    }

    private function user(string $email, string $name, UserRole $role, string $passwordHash): User
    {
        $user = new User(['name' => $name, 'email' => $email, 'role' => $role, 'locale' => config('app.locale') === 'fi' ? 'fi' : 'en', 'is_active' => true]);
        $user->forceFill(['password' => $passwordHash])->save();

        return $user;
    }
}
