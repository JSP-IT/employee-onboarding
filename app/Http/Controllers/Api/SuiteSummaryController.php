<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use App\Oidc\InvalidToken;
use App\Oidc\LinkingRefused;
use App\Oidc\OidcClient;
use App\Oidc\ProviderUnavailable;
use App\Oidc\Settings;
use App\Oidc\UserLinker;
use App\Onboarding\Progress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/suite/summary: the numbers that the JSP Business Suite dashboard shows for this application (integration
 * contract 1). The caller sends the person's access token from the provider; the numbers are counted with the
 * person's own permissions, exactly as the dashboard and the My tasks page count them.
 */
class SuiteSummaryController extends Controller
{
    public const CONTRACT = 1;

    public function __invoke(Request $request, OidcClient $oidc, UserLinker $linker): JsonResponse
    {
        abort_unless(Settings::enabled(), 404);

        $token = $request->bearerToken();
        if ($token === null || trim($token) === '') {
            return $this->error(401, 'missing bearer token', 'Bearer');
        }
        try {
            $claims = $oidc->verifyAccessToken(trim($token));
        } catch (ProviderUnavailable) {
            return $this->error(503, 'single sign-on provider is not reachable');
        } catch (InvalidToken) {
            return $this->error(401, 'invalid token', 'Bearer error="invalid_token"');
        }

        $role = UserRole::fromProviderRoles($claims->roles);
        if ($role === null) {
            return $this->error(403, 'no access');
        }
        try {
            $user = $linker->link($claims, $role);
        } catch (LinkingRefused) {
            return $this->error(403, 'no access');
        }
        if (! $user->is_active) {
            return $this->error(403, 'no access');
        }

        $locale = $request->getPreferredLanguage([config('app.locale'), ...array_diff(config('app.supported_locales'), [config('app.locale')])]);

        return response()->json([
            'contract' => self::CONTRACT,
            'app' => Settings::clientId(),
            'items' => $this->items($user, (string) $locale),
        ])->header('Cache-Control', 'no-store');
    }

    /** @return list<array{id: string, label: string, value: int, tone: string, url: string}> */
    private function items(User $user, string $locale): array
    {
        $today = CarbonImmutable::today();
        // The same tasks as on the My tasks page: open tasks the person is responsible for in active plans.
        $mine = PlanTask::query()->assignedTo($user)->whereNull('completed_at');
        $open = (clone $mine)->count();
        $overdue = (clone $mine)->where('due_date', '<', $today->toDateString())->count();

        $base = Settings::baseUrl();
        $item = fn (string $id, int $value, string $tone, string $path) => [
            'id' => $id,
            'label' => __('sso.summary.'.$id, [], $locale),
            'value' => $value,
            'tone' => $value === 0 ? 'neutral' : $tone,
            'url' => $base.$path,
        ];
        $items = [
            $item('my_open_tasks', $open, 'neutral', route('tasks.mine', [], false)),
            $item('my_overdue_tasks', $overdue, 'danger', route('tasks.mine', [], false)),
        ];

        if (! $user->canSupervise()) {
            // The employee confirms the completed tasks of their own plan on their dashboard.
            $toConfirm = PlanTask::query()->whereNotNull('completed_at')->where('requires_confirmation', true)->whereNull('confirmed_at')
                ->whereHas('plan', fn (Builder $plan) => $plan->where('employee_user_id', $user->id)->where('status', '!=', PlanStatus::Archived->value))
                ->count();
            $items[] = $item('to_confirm', $toConfirm, 'warning', route('dashboard', [], false));

            return $items;
        }

        // The same plans and tasks as on the supervisor dashboard: the active plans the person may see.
        $active = Plan::query()->visibleTo($user)->status(PlanStatus::Active)->with('tasks')->get();
        $tasks = $active->flatMap(fn (Plan $plan) => $plan->tasks);
        $plans = route('plans.index', ['status' => 'active'], false);
        $items[] = $item('overdue_tasks', Progress::of($tasks, $today)->overdue, 'danger', $plans);
        $items[] = $item('active_plans', $active->count(), 'neutral', $plans);

        return $items;
    }

    private function error(int $status, string $message, ?string $challenge = null): JsonResponse
    {
        $response = response()->json(['message' => $message], $status)->header('Cache-Control', 'no-store');

        return $challenge === null ? $response : $response->header('WWW-Authenticate', $challenge);
    }
}
