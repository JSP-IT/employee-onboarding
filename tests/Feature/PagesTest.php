<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Template;
use App\Models\TemplateTask;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every page renders for every demo user in both languages, without untranslated keys. */
class PagesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_PATTERN = '/\b(?:app|auth|account|admin|dashboard|enums|errors|plans|report|templates|validation)\.[a-z_]+(?:\.[a-z_]+)*\b/';

    public static function localesAndUsers(): array
    {
        $cases = [];
        foreach (['fi', 'en'] as $locale) {
            foreach (['admin', 'supervisor', 'lead', 'it', 'employee'] as $user) {
                $cases["{$locale} {$user}"] = [$locale, $user];
            }
        }

        return $cases;
    }

    #[DataProvider('localesAndUsers')]
    public function test_pages_render_without_missing_translations(string $locale, string $who): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(9, 0));
        config(['app.locale' => $locale]);
        $this->seed(DemoDataSeeder::class);
        $user = User::query()->where('email', "{$who}@example.com")->firstOrFail();

        $pages = [route('dashboard'), route('tasks.mine'), route('account')];
        $plans = Plan::query()->get()->filter(fn (Plan $plan) => $user->can('view', $plan));
        foreach ($plans as $plan) {
            $pages[] = route('plans.show', $plan);
            $pages[] = route('plans.report', $plan);
        }
        if ($user->canSupervise()) {
            // The lead supervisor has no plans in the demo data, which covers the empty pages.
            $plan = $plans->first();
            $template = Template::query()->firstOrFail();
            array_push($pages,
                route('plans.index'),
                route('plans.index', ['status' => 'all', 'q' => 'ä']),
                route('plans.index', ['status' => 'archived']),
                route('plans.create'),
                route('templates.index'),
                route('templates.show', $template),
                route('templates.create'),
                route('templates.edit', $template),
                route('templates.tasks.create', $template),
                route('template-tasks.edit', TemplateTask::query()->firstOrFail()),
            );
            if ($plan !== null && $user->can('update', $plan)) {
                $pages[] = route('plans.edit', $plan);
                $pages[] = route('plans.tasks.create', $plan);
                $pages[] = route('tasks.edit', PlanTask::query()->where('plan_id', $plan->id)->firstOrFail());
            }
        }
        if ($user->isAdmin()) {
            array_push($pages, route('users.index'), route('users.create'), route('users.edit', User::query()->where('email', 'supervisor@example.com')->sole()), route('settings'));
        }

        $this->actingAs($user)->withSession(['locale' => $locale]);
        foreach ($pages as $url) {
            $response = $this->get($url);
            $response->assertOk();
            if (str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
                $this->assertNoTranslationKeys($response->getContent(), $url);
            }
        }
        $this->assertGreaterThanOrEqual(3, count($pages));
    }

    public function test_the_demo_data_shows_every_state(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(9, 0));
        config(['app.locale' => 'en']);
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(5, Template::query()->count());
        $this->assertSame(['active', 'active', 'archived', 'completed'], Plan::query()->orderBy('status')->pluck('status')->map->value->all());
        $emma = Plan::query()->where('employee_name', 'Emma Example')->sole();
        $progress = $emma->progress();
        $this->assertGreaterThan(0, $progress->overdue);
        $this->assertGreaterThan(0, $progress->awaitingConfirmation);
        $this->assertGreaterThan(0, $progress->finished);
        $this->assertFalse($progress->isComplete());

        // Seeding again does not duplicate anything.
        $this->seed(DemoDataSeeder::class);
        $this->assertSame(5, Template::query()->count());
    }

    public function test_guest_pages_render_in_both_languages(): void
    {
        foreach (['fi', 'en'] as $locale) {
            $this->withSession(['locale' => $locale]);
            $setup = $this->get(route('setup'))->assertOk();
            $this->assertNoTranslationKeys($setup->getContent(), 'setup');

            User::factory()->create();
            $login = $this->get(route('login'))->assertOk();
            $this->assertNoTranslationKeys($login->getContent(), 'login');
            User::query()->delete();
        }
    }

    public function test_error_pages_are_translated(): void
    {
        $user = $this->employee(['locale' => 'fi']);
        $response = $this->actingAs($user)->get(route('plans.show', 999999));
        $response->assertNotFound()->assertSee(__('errors.404.title', [], 'fi'));
        $this->assertNoTranslationKeys($response->getContent(), '404');

        $this->get(route('users.index'))->assertForbidden()->assertSee(__('errors.403.title', [], 'fi'));
    }

    private function assertNoTranslationKeys(string $html, string $url): void
    {
        $text = strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html) ?? '');
        $this->assertSame(0, preg_match(self::KEY_PATTERN, $text, $match), 'Untranslated key "'.($match[0] ?? '')."\" on {$url}");
    }
}
