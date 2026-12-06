<?php

namespace Database\Seeders;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use App\Onboarding\PlanBuilder;
use App\Onboarding\TaskCompletion;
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

    private bool $fi;

    /** @var array<string, User> */
    private array $users = [];

    public function run(): void
    {
        if (Template::query()->exists()) {
            $this->command?->warn('Templates already exist: the demo data was not added.');

            return;
        }

        $this->fi = config('app.locale') === 'fi';
        $today = CarbonImmutable::today();

        DB::transaction(function () use ($today) {
            Setting::current()->update(['organization_name' => $this->t('Esimerkki Oy', 'Example Ltd')]);

            $password = Hash::make(self::PASSWORD);
            $this->users = [
                'admin' => $this->user('admin@example.com', $this->t('Hanna Henkilöstö', 'Helen HR'), UserRole::Admin, $password),
                'supervisor' => $this->user('supervisor@example.com', $this->t('Sami Esihenkilö', 'Sam Supervisor'), UserRole::Supervisor, $password),
                'lead' => $this->user('lead@example.com', $this->t('Liisa Tiiminvetäjä', 'Lisa Lead'), UserRole::Supervisor, $password),
                'it' => $this->user('it@example.com', $this->t('Iiro IT-tuki', 'Ian IT Support'), UserRole::Employee, $password),
                'employee' => $this->user('employee@example.com', $this->t('Emilia Esimerkki', 'Emma Example'), UserRole::Employee, $password),
            ];

            $templates = [];
            foreach ($this->templates() as $key => $definition) {
                $templates[$key] = $this->template($definition);
            }

            $builder = new PlanBuilder;

            // 1. Started three working days ago, with an employee account: progress, overdue work and confirmations.
            $emma = $builder->create([
                'employee_name' => $this->users['employee']->name,
                'employee_user_id' => $this->users['employee']->id,
                'job_title' => $this->t('Asiakaspalveluasiantuntija', 'Customer service specialist'),
                'team' => $this->t('Asiakaspalvelu', 'Customer service'),
                'start_date' => WorkingDays::shift($today, -3),
                'supervisor_id' => $this->users['supervisor']->id,
                'welcome_message' => $this->t(
                    "Tervetuloa joukkoomme! Ensimmäiset viikot on tarkoitettu oppimiseen: kysy rohkeasti, kaikki ovat aloittaneet joskus.\nTyökaverisi Pekka auttaa sinua arjen asioissa.",
                    "Welcome to the team! The first weeks are for learning, so please ask anything: everyone has been new once.\nYour work buddy Peter will help you with everyday things.",
                ),
            ], [$templates['first_day'], $templates['first_week'], $templates['it'], $templates['safety'], $templates['company']], $this->users['supervisor']);
            $this->completePast($emma, $today, open: ['aup'], unconfirmed: ['equipment', 'first_aid']);
            $this->scheduleSessions($emma);

            // 2. Starts in eight working days; no account yet, so the supervisor records the employee's tasks.
            $oliver = $builder->create([
                'employee_name' => $this->t('Oskari Varasto', 'Oliver Stock'),
                'job_title' => $this->t('Varastotyöntekijä', 'Warehouse operative'),
                'team' => $this->t('Logistiikka', 'Logistics'),
                'start_date' => WorkingDays::shift($today, 8),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['it'], $templates['safety']], $this->users['supervisor']);
            $this->completePast($oliver, $today);

            // 3. Started four months ago and completed.
            $noah = $builder->create([
                'employee_name' => $this->t('Noora Kehittäjä', 'Noah Developer'),
                'job_title' => $this->t('Ohjelmistokehittäjä', 'Software developer'),
                'team' => $this->t('Tuotekehitys', 'Product development'),
                'start_date' => WorkingDays::shift($today, -85),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['first_week'], $templates['it'], $templates['company']], $this->users['supervisor']);
            $this->completePast($noah, $today, all: true);

            // 4. Completed last year and archived.
            $laura = $builder->create([
                'employee_name' => $this->t('Laura Kesätyöntekijä', 'Laura Summer'),
                'job_title' => $this->t('Kesätyöntekijä', 'Summer employee'),
                'team' => $this->t('Asiakaspalvelu', 'Customer service'),
                'start_date' => WorkingDays::shift($today->subYear(), 0),
                'supervisor_id' => $this->users['supervisor']->id,
            ], [$templates['first_day'], $templates['safety']], $this->users['supervisor']);
            $this->completePast($laura, $today, all: true);
            $laura->forceFill(['status' => PlanStatus::Archived, 'archived_at' => $today->subMonths(10)->setTime(9, 0)])->save();
        });
    }

    private function t(string $fi, string $en): string
    {
        return $this->fi ? $fi : $en;
    }

    private function user(string $email, string $name, UserRole $role, string $passwordHash): User
    {
        $user = new User(['name' => $name, 'email' => $email, 'role' => $role, 'locale' => $this->fi ? 'fi' : 'en', 'is_active' => true]);
        $user->forceFill(['password' => $passwordHash])->save();

        return $user;
    }

    /** @param  array{name: string, description: string, stages: list<array{name: string, tasks: list<array<string, mixed>>}>}  $definition */
    private function template(array $definition): Template
    {
        $template = new Template(['name' => $definition['name'], 'description' => $definition['description'], 'is_active' => true]);
        $template->created_by_id = $this->users['admin']->id;
        $template->save();

        foreach ($definition['stages'] as $position => $stageDefinition) {
            $stage = $template->stages()->create(['name' => $stageDefinition['name'], 'position' => $position + 1]);
            foreach ($stageDefinition['tasks'] as $task) {
                $byRole = in_array($task['responsible'], ['employee', 'supervisor'], true);
                $stage->tasks()->create([
                    'title' => $task['title'],
                    'instructions' => $task['instructions'] ?? null,
                    'resource_url' => $task['url'] ?? null,
                    'kind' => $task['kind'] ?? TaskKind::Task,
                    'responsible' => $byRole ? $task['responsible'] : Responsible::User->value,
                    'responsible_user_id' => $byRole ? null : $this->users[$task['responsible']]->id,
                    'due_offset' => $task['day'],
                    'duration_minutes' => $task['minutes'] ?? null,
                    'requires_confirmation' => $task['confirm'] ?? false,
                ]);
            }
        }

        return $template;
    }

    /**
     * Marks the tasks due before today as done (on their deadline) and confirms them, except the tasks named in
     * $open (left undone) and $unconfirmed (done but not yet confirmed). With $all, every task is finished.
     *
     * @param  list<string>  $open
     * @param  list<string>  $unconfirmed
     */
    private function completePast(Plan $plan, CarbonImmutable $today, array $open = [], array $unconfirmed = [], bool $all = false): void
    {
        $titles = $this->taskTitles();
        foreach ($plan->tasks()->get() as $task) {
            $task->setRelation('plan', $plan);
            $key = array_search($task->title, $titles, true);
            if (! $all && ($task->due_date->gte($today) || in_array($key, $open, true))) {
                continue;
            }
            $doneAt = $task->due_date->setTime(9 + $task->id % 6, ($task->id * 7) % 60);
            $task->forceFill(['completed_at' => $doneAt, 'completed_by_id' => $task->responsibleUserId() ?? $plan->supervisor_id]);
            if ($task->requires_confirmation && ! in_array($key, $unconfirmed, true)) {
                $task->forceFill(['confirmed_at' => $doneAt->addHour(), 'confirmed_by_id' => $plan->employee_user_id ?? $plan->supervisor_id]);
            }
            $task->save();
        }
        TaskCompletion::refreshStatus($plan);
        if ($plan->status === PlanStatus::Completed) {
            $plan->forceFill(['completed_at' => PlanTask::query()->where('plan_id', $plan->id)->max('confirmed_at')
                ?? PlanTask::query()->where('plan_id', $plan->id)->max('completed_at')])->save();
        }
    }

    /** Gives the upcoming sessions of a plan a time and a place. */
    private function scheduleSessions(Plan $plan): void
    {
        foreach ($plan->tasks()->where('kind', TaskKind::Session->value)->whereNull('completed_at')->get() as $task) {
            $task->update([
                'scheduled_at' => CarbonImmutable::parse($task->due_date->toDateString().' 13:00', config('app.timezone'))->utc(),
                'location' => $this->t('Neuvotteluhuone Kuusi', 'Meeting room Spruce'),
            ]);
        }
    }

    /** @return array<string, string> the tasks that completePast() refers to by key */
    private function taskTitles(): array
    {
        return [
            'aup' => $this->t('Lue ja hyväksy tietojärjestelmien käyttösäännöt', 'Read and accept the acceptable use policy'),
            'equipment' => $this->t('Luovuta tietokone ja puhelin', 'Hand over the laptop and phone'),
            'first_aid' => $this->t('Ensiapu: ensiapukaapit, ensiapuhenkilöt ja avun hälyttäminen', 'First aid: kits, first-aiders and calling for help'),
        ];
    }

    /** @return array<string, array{name: string, description: string, stages: list<array{name: string, tasks: list<array<string, mixed>>}>}> */
    private function templates(): array
    {
        $titles = $this->taskTitles();

        return [
            'first_day' => [
                'name' => $this->t('Ensimmäinen työpäivä', 'First working day'),
                'description' => $this->t(
                    'Valmistelut ennen ensimmäistä päivää ja ensimmäisen päivän ohjelma: vastaanotto, tilat, tiimi ja käytännöt.',
                    'Preparations before the first day and the programme of the first day: welcome, premises, team and practicalities.',
                ),
                'stages' => [
                    ['name' => $this->t('Ennen ensimmäistä päivää', 'Before the first day'), 'tasks' => [
                        ['title' => $this->t('Lähetä tervetuloviesti: aloitusaika, osoite ja yhteyshenkilö', 'Send a welcome message: start time, address and contact person'), 'responsible' => 'supervisor', 'day' => -5,
                            'instructions' => $this->t('Kerro myös, missä ilmoittaudutaan, mitä otetaan mukaan ja missä syödään lounas.', 'Also say where to report, what to bring and where to have lunch.')],
                        ['title' => $this->t('Kerro tiimille, kuka aloittaa ja milloin', 'Tell the team who is starting and when'), 'responsible' => 'supervisor', 'day' => -3],
                        ['title' => $this->t('Valmistele työpiste, avaimet ja kulkukortti', 'Prepare the workstation, keys and access card'), 'responsible' => 'supervisor', 'day' => -2],
                        ['title' => $this->t('Nimeä työkaveri, joka auttaa ensimmäisinä viikkoina', 'Name a work buddy for the first weeks'), 'responsible' => 'supervisor', 'day' => -2],
                    ]],
                    ['name' => $this->t('Ensimmäinen päivä', 'First day'), 'tasks' => [
                        ['title' => $this->t('Vastaanotto ja kierros toimitiloissa', 'Welcome and tour of the premises'), 'responsible' => 'supervisor', 'day' => 0, 'kind' => TaskKind::Session, 'minutes' => 60,
                            'instructions' => $this->t('Näytä työpiste, taukotila, wc:t, varastot ja hätäuloskäynnit.', 'Show the workstation, break room, toilets, storage and emergency exits.')],
                        ['title' => $this->t('Esittele tiimi ja työkaveri', 'Introduce the team and the work buddy'), 'responsible' => 'supervisor', 'day' => 0],
                        ['title' => $this->t('Vastaanota avaimet ja kulkukortti', 'Collect the keys and access card'), 'responsible' => 'employee', 'day' => 0, 'confirm' => true],
                        ['title' => $this->t('Sovi työajat, tauot ja poissaoloista ilmoittaminen', 'Agree on working hours, breaks and how to report absences'), 'responsible' => 'supervisor', 'day' => 0],
                        ['title' => $this->t('Lue ensimmäisen päivän opas', 'Read the first-day guide'), 'responsible' => 'employee', 'day' => 0, 'url' => 'https://intranet.example.com/first-day'],
                    ]],
                ],
            ],
            'first_week' => [
                'name' => $this->t('Ensimmäinen työviikko', 'First working week'),
                'description' => $this->t(
                    'Työtehtäviin ja työkaluihin tutustuminen, tavoitteet koeajalle ja palaute viikon lopussa.',
                    'Getting to know the work and the tools, goals for the trial period and feedback at the end of the week.',
                ),
                'stages' => [
                    ['name' => $this->t('Ensimmäinen viikko', 'First week'), 'tasks' => [
                        ['title' => $this->t('Päivittäinen lyhyt tilannekatsaus esihenkilön kanssa', 'Short daily check-in with the supervisor'), 'responsible' => 'supervisor', 'day' => 1],
                        ['title' => $this->t('Käy läpi tehtävänkuva ja koeajan tavoitteet', 'Go through the job description and the goals for the trial period'), 'responsible' => 'supervisor', 'day' => 2, 'kind' => TaskKind::Session, 'minutes' => 45],
                        ['title' => $this->t('Seuraa kokeneen työkaverin työtä', 'Shadow an experienced colleague'), 'responsible' => 'employee', 'day' => 2, 'kind' => TaskKind::Training, 'minutes' => 240],
                        ['title' => $this->t('Opettele tärkeimmät työvälineet', 'Learn the main work tools'), 'responsible' => 'employee', 'day' => 3, 'kind' => TaskKind::Training,
                            'instructions' => $this->t('Työkaveri näyttää asiakasjärjestelmän, tikettijonon ja yhteiset kansiot.', 'Your work buddy shows you the customer system, the ticket queue and the shared folders.')],
                        ['title' => $this->t('Suorita tietosuojakoulutus', 'Complete the data protection training'), 'responsible' => 'employee', 'day' => 4, 'kind' => TaskKind::Training, 'minutes' => 30, 'confirm' => true,
                            'url' => 'https://learning.example.com/data-protection'],
                        ['title' => $this->t('Ensimmäisen viikon palautekeskustelu', 'Feedback discussion at the end of the first week'), 'responsible' => 'supervisor', 'day' => 4, 'kind' => TaskKind::Session, 'minutes' => 30],
                    ]],
                ],
            ],
            'it' => [
                'name' => $this->t('IT-laitteet ja tunnukset', 'IT equipment and accounts'),
                'description' => $this->t(
                    'Laitteet, käyttäjätunnukset ja käyttöoikeudet valmiiksi ennen ensimmäistä päivää sekä tietoturvan perusteet.',
                    'Equipment, user accounts and access rights ready before the first day, and the basics of information security.',
                ),
                'stages' => [
                    ['name' => $this->t('IT-valmistelut ennen ensimmäistä päivää', 'IT preparations before the first day'), 'tasks' => [
                        ['title' => $this->t('Tilaa tietokone ja puhelin', 'Order a laptop and a phone'), 'responsible' => 'it', 'day' => -10],
                        ['title' => $this->t('Luo käyttäjätunnus ja sähköpostiosoite', 'Create the user account and email address'), 'responsible' => 'it', 'day' => -3],
                        ['title' => $this->t('Lisää oikeisiin ryhmiin ja jaettuihin kansioihin', 'Add to the right groups and shared folders'), 'responsible' => 'it', 'day' => -2,
                            'instructions' => $this->t('Esihenkilö kertoo tarvittavat käyttöoikeudet. Anna vain työssä tarvittavat oikeudet.', 'The supervisor tells which access rights are needed. Grant only what the work requires.')],
                    ]],
                    ['name' => $this->t('Laitteet ja tunnukset käyttöön', 'Equipment and accounts in use'), 'tasks' => [
                        ['title' => $titles['equipment'], 'responsible' => 'it', 'day' => 0, 'confirm' => true],
                        ['title' => $this->t('Ota käyttöön monivaiheinen tunnistautuminen', 'Set up multi-factor authentication'), 'responsible' => 'employee', 'day' => 0,
                            'instructions' => $this->t('Asenna todennussovellus puhelimeen ja seuraa ohjetta. IT-tuki auttaa tarvittaessa.', 'Install the authenticator app on your phone and follow the guide. IT support helps if needed.'),
                            'url' => 'https://intranet.example.com/it/mfa'],
                        ['title' => $titles['aup'], 'responsible' => 'employee', 'day' => 1, 'confirm' => true, 'url' => 'https://intranet.example.com/it/acceptable-use'],
                        ['title' => $this->t('Tietoturvan perusteet -koulutus', 'Information security basics training'), 'responsible' => 'employee', 'day' => 4, 'kind' => TaskKind::Training, 'minutes' => 45,
                            'url' => 'https://learning.example.com/security-basics'],
                    ]],
                ],
            ],
            'safety' => [
                'name' => $this->t('Työturvallisuusperehdytys', 'Workplace safety orientation'),
                'description' => $this->t(
                    'Työturvallisuuslain mukainen perehdytys: poistuminen, ensiapu, oman työn vaarat, suojaimet ja ilmoittaminen. Työntekijä vahvistaa keskeiset kohdat.',
                    'Safety orientation as required by occupational safety law: evacuation, first aid, the hazards of the work, protective equipment and reporting. The employee confirms the key items.',
                ),
                'stages' => [
                    ['name' => $this->t('Työturvallisuus', 'Safety'), 'tasks' => [
                        ['title' => $this->t('Paloturvallisuus ja poistuminen: uloskäynnit, kokoontumispaikka ja sammuttimet', 'Fire safety and evacuation: exits, assembly point and extinguishers'), 'responsible' => 'supervisor', 'day' => 0, 'kind' => TaskKind::Session, 'minutes' => 30, 'confirm' => true],
                        ['title' => $titles['first_aid'], 'responsible' => 'supervisor', 'day' => 1, 'kind' => TaskKind::Session, 'minutes' => 15, 'confirm' => true],
                        ['title' => $this->t('Oman työn vaarat ja henkilösuojaimet', 'Hazards of the work and personal protective equipment'), 'responsible' => 'supervisor', 'day' => 2, 'kind' => TaskKind::Session, 'minutes' => 30, 'confirm' => true],
                        ['title' => $this->t('Säädä työpisteen ergonomia', 'Adjust the ergonomics of the workstation'), 'responsible' => 'employee', 'day' => 2, 'url' => 'https://intranet.example.com/safety/ergonomics'],
                        ['title' => $this->t('Opettele ilmoittamaan vaaratilanteista ja läheltä piti -tilanteista', 'Learn how to report incidents and near misses'), 'responsible' => 'employee', 'day' => 4, 'confirm' => true,
                            'url' => 'https://intranet.example.com/safety/report'],
                        ['title' => $this->t('Tutustu työterveyshuollon palveluihin', 'Get to know the occupational health services'), 'responsible' => 'employee', 'day' => 4],
                    ]],
                ],
            ],
            'company' => [
                'name' => $this->t('Yrityksen yleisperehdytys', 'General company introduction'),
                'description' => $this->t(
                    'Yrityksen historia, arvot, organisaatio, henkilöstöohje sekä palkka-, työaika- ja lomakäytännöt. Päättyy koeajan arviointikeskusteluun.',
                    'The company\'s history, values and organisation, the employee handbook and pay, working time and holiday practices. Ends with the trial-period review.',
                ),
                'stages' => [
                    ['name' => $this->t('Yritys ja käytännöt', 'Company and practices'), 'tasks' => [
                        ['title' => $this->t('Yrityksen historia, arvot ja strategia', 'Company history, values and strategy'), 'responsible' => 'admin', 'day' => 2, 'kind' => TaskKind::Session, 'minutes' => 60],
                        ['title' => $this->t('Tutustu organisaatioon: kuka tekee mitäkin', 'Get to know the organisation: who does what'), 'responsible' => 'employee', 'day' => 2, 'url' => 'https://intranet.example.com/organisation'],
                        ['title' => $this->t('Lue henkilöstöohje', 'Read the employee handbook'), 'responsible' => 'employee', 'day' => 3, 'confirm' => true, 'url' => 'https://intranet.example.com/handbook'],
                        ['title' => $this->t('Palkka, työaika ja lomat', 'Pay, working time and holidays'), 'responsible' => 'admin', 'day' => 3, 'kind' => TaskKind::Session, 'minutes' => 30],
                    ]],
                    ['name' => $this->t('Koeajan päätteeksi', 'End of the trial period'), 'tasks' => [
                        ['title' => $this->t('Koeajan arviointikeskustelu', 'Trial-period review discussion'), 'responsible' => 'supervisor', 'day' => 60, 'kind' => TaskKind::Session, 'minutes' => 45,
                            'instructions' => $this->t('Käykää läpi tavoitteet, palaute molempiin suuntiin ja perehdytyksen onnistuminen.', 'Go through the goals, feedback in both directions and how the onboarding went.')],
                    ]],
                ],
            ],
        ];
    }
}
