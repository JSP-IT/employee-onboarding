<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\User;
use App\Oidc\Settings;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/suite/notifications?since=: the person's notifications for the bell of the JSP-IT Business Suite dashboard
 * (integration contract 1), from the data the application already has:
 *
 * - `task_assigned`: a task of an active plan given to the person by name (responsible "a named user"), by someone
 *   else: the plan's creator when the task came with the plan, otherwise someone who manages the plan when the person
 *   does not (a supervisor or administrator adding a task to their own plan gets none). Time when the task was added.
 *   The application does not store when a task was given to another person, so a task moved to the person later keeps
 *   the time it was added.
 * - `task_due`: an open task the person is responsible for (as on the My tasks page) is due within the "due soon" days
 *   of the settings. Time the start of the first of those days (not before the task was added).
 * - `task_overdue`: such a task is past its due date. Time the start of the day after the due date.
 * - `task_to_confirm`: a task that asks for confirmation was marked done by someone else and waits for the person's
 *   confirmation: the employee, or for an employee without an account the plan's supervisor, who records the
 *   confirmation then (administrators may too, but are not notified of every plan). Time when it was marked done.
 * - `new_onboarding`: a plan made by someone else where the person is the employee or the supervisor. Time when the
 *   plan was made.
 *
 * Archived plans give no notifications, and the task notifications follow the person's tasks like the My tasks page.
 * The application does not keep track of what was read: the dashboard does.
 */
class SuiteNotificationsController extends SuiteController
{
    public const MAX_ITEMS = 100;

    /** Days back without `since`. */
    public const DEFAULT_DAYS = 30;

    public const KINDS = ['task_assigned', 'task_due', 'task_overdue', 'task_to_confirm', 'new_onboarding'];

    /** A task added within this many seconds of its plan came with the plan (from the template). */
    private const WITH_PLAN_SECONDS = 60;

    /** RFC 3339 date and time, e.g. 2026-11-12T08:00:00Z or 2026-11-12T10:00:00.5+02:00. */
    private const SINCE = '/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(\.\d{1,9})?([Zz]|[+-](\d{2}):(\d{2}))$/';

    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $locale = $this->locale($request);
        $since = self::since($request->query('since'));
        if ($since === false) {
            return $this->error(400, __('sso.notifications.since', [], $locale));
        }
        $since ??= CarbonImmutable::now()->subDays(self::DEFAULT_DAYS);
        $now = CarbonImmutable::now((string) config('app.timezone'));

        $rows = array_filter(
            [...$this->assigned($user, $since, $locale), ...$this->deadlines($user, $now, $locale), ...$this->toConfirm($user, $since, $locale), ...$this->onboardings($user, $since, $locale)],
            fn (array $row) => $row['at']->greaterThanOrEqualTo($since) && $row['at']->lessThanOrEqualTo($now),
        );
        usort($rows, fn (array $a, array $b) => [$b['at']->getTimestamp(), $a['item']['id']] <=> [$a['at']->getTimestamp(), $b['item']['id']]);

        return $this->answer([
            'kinds' => array_map(fn (string $kind) => ['id' => $kind, 'label' => __('sso.notifications.kinds.'.$kind, [], $locale)], self::KINDS),
            'items' => array_map(fn (array $row) => $row['item'], array_slice($rows, 0, self::MAX_ITEMS)),
        ]);
    }

    /**
     * The `since` parameter: the time, null when it is not given, or false when it is not an RFC 3339 date and time.
     * A `+` that a caller forgot to encode arrives as a space and is read as `+`.
     */
    public static function since(mixed $value): CarbonImmutable|false|null
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            return false;
        }
        $value = (string) preg_replace('/ (\d{2}:\d{2})$/', '+$1', $value);
        if (preg_match(self::SINCE, $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59 || (isset($m[9]) && ((int) $m[9] > 23 || (int) $m[10] > 59))) {
            return false;
        }

        return CarbonImmutable::parse(strtoupper($value));
    }

    /**
     * Tasks given to the person by name by someone else.
     *
     * @return list<array{at: CarbonImmutable, item: array<string, mixed>}>
     */
    private function assigned(User $user, CarbonImmutable $since, string $locale): array
    {
        $tasks = PlanTask::query()
            ->where('responsible', Responsible::User->value)->where('responsible_user_id', $user->id)
            ->whereNull('completed_at')
            ->where('created_at', '>=', self::stored($since))
            ->where(fn (Builder $q) => $q->whereNull('idempotency_user_id')->orWhere('idempotency_user_id', '!=', $user->id))
            ->whereHas('plan', fn (Builder $plan) => $plan->where('status', PlanStatus::Active->value))
            ->with('plan')->orderBy('id')->get();

        $rows = [];
        foreach ($tasks as $task) {
            $at = self::time($task->created_at);
            $plan = $task->plan;
            $withPlan = $plan->created_at !== null && $at->lessThanOrEqualTo(self::time($plan->created_at)->addSeconds(self::WITH_PLAN_SECONDS));
            $byOther = $withPlan ? $plan->created_by_id !== $user->id : ! Gate::forUser($user)->allows('update', $plan);
            if ($byOther) {
                $rows[] = $this->row($user, $task, 'assigned', 'task_assigned', 'info', $at, __('sso.notifications.assigned', ['title' => $task->title], $locale), $locale);
            }
        }

        return $rows;
    }

    /**
     * The person's open tasks that are due soon or late.
     *
     * @return list<array{at: CarbonImmutable, item: array<string, mixed>}>
     */
    private function deadlines(User $user, CarbonImmutable $now, string $locale): array
    {
        $today = $now->startOfDay();
        $days = Setting::current()->due_soon_days;
        $tasks = PlanTask::query()->assignedTo($user)->whereNull('completed_at')
            ->where('due_date', '<=', $today->addDays($days)->toDateString())
            ->with('plan')->orderBy('id')->get();

        $rows = [];
        foreach ($tasks as $task) {
            $due = CarbonImmutable::parse($task->due_date->toDateString(), $today->getTimezone())->startOfDay();
            $added = self::time($task->created_at);
            $date = Format::date($due, $locale);
            $rows[] = $due->lessThan($today)
                ? $this->row($user, $task, 'overdue', 'task_overdue', 'danger', $due->addDay()->max($added), __('sso.notifications.overdue', ['date' => $date, 'title' => $task->title], $locale), $locale)
                : $this->row($user, $task, 'due', 'task_due', 'warning', $due->subDays($days)->max($added), __('sso.notifications.due', ['date' => $date, 'title' => $task->title], $locale), $locale);
        }

        return $rows;
    }

    /**
     * Tasks marked done by someone else that wait for the person's confirmation.
     *
     * @return list<array{at: CarbonImmutable, item: array<string, mixed>}>
     */
    private function toConfirm(User $user, CarbonImmutable $since, string $locale): array
    {
        $tasks = PlanTask::query()
            ->where('requires_confirmation', true)->whereNull('confirmed_at')
            ->where('completed_at', '>=', self::stored($since))
            ->where(fn (Builder $q) => $q->whereNull('completed_by_id')->orWhere('completed_by_id', '!=', $user->id))
            ->whereHas('plan', fn (Builder $plan) => $plan->where('status', '!=', PlanStatus::Archived->value)
                ->where(fn (Builder $q) => $q->where('employee_user_id', $user->id)->orWhere(fn (Builder $q) => $q->whereNull('employee_user_id')->where('supervisor_id', $user->id))))
            ->with(['plan', 'completedBy'])->orderBy('id')->get()
            ->filter(fn (PlanTask $task) => Gate::forUser($user)->allows('confirm', $task));

        $rows = [];
        foreach ($tasks as $task) {
            $doneBy = $task->completedBy === null ? null : __('sso.notifications.done_by', ['name' => $task->completedBy->name], $locale);
            $rows[] = $this->row($user, $task, 'confirm', 'task_to_confirm', 'warning', self::time($task->completed_at), __('sso.notifications.to_confirm', ['title' => $task->title], $locale), $locale, $doneBy);
        }

        return $rows;
    }

    /**
     * Plans made by someone else where the person is the employee or the supervisor.
     *
     * @return list<array{at: CarbonImmutable, item: array<string, mixed>}>
     */
    private function onboardings(User $user, CarbonImmutable $since, string $locale): array
    {
        $plans = Plan::query()
            ->where('status', '!=', PlanStatus::Archived->value)
            ->where('created_at', '>=', self::stored($since))
            ->where(fn (Builder $q) => $q->where('employee_user_id', $user->id)->orWhere('supervisor_id', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('created_by_id')->orWhere('created_by_id', '!=', $user->id))
            ->orderBy('id')->get()
            ->filter(fn (Plan $plan) => Gate::forUser($user)->allows('view', $plan));

        $rows = [];
        foreach ($plans as $plan) {
            $own = $plan->employee_user_id === $user->id;
            $item = [
                'id' => 'plan:'.$plan->id.':new',
                'kind' => 'new_onboarding',
                'severity' => 'info',
                'title' => self::clip($own ? __('sso.notifications.own_plan', [], $locale) : __('sso.notifications.supervised_plan', ['name' => $plan->employee_name], $locale), 160),
                'detail' => self::clip(implode(' · ', array_filter([
                    __('sso.tasks.start', ['date' => Format::date($plan->start_date, $locale)], $locale),
                    $plan->job_title,
                    $plan->team,
                ])), 200),
            ];
            $at = self::time($plan->created_at);
            $rows[] = ['at' => $at, 'item' => $item + ['time' => $at->toRfc3339String(), 'url' => Settings::baseUrl().route('plans.show', $plan, false)]];
        }

        return $rows;
    }

    /**
     * A task's notification: its onboarding as the detail, and its plan as the page, or the My tasks page for a person
     * who may not open the plan.
     *
     * @return array{at: CarbonImmutable, item: array<string, mixed>}
     */
    private function row(User $user, PlanTask $task, string $suffix, string $kind, string $severity, CarbonImmutable $at, string $title, string $locale, ?string $more = null): array
    {
        $detail = implode(' · ', array_filter([__('sso.feed.onboarding', ['name' => $task->plan->employee_name], $locale), $more]));
        $path = Gate::forUser($user)->allows('view', $task->plan) ? route('plans.show', $task->plan, false) : route('tasks.mine', [], false);

        return ['at' => $at, 'item' => [
            'id' => 'task:'.$task->id.':'.$suffix,
            'kind' => $kind,
            'severity' => $severity,
            'title' => self::clip($title, 160),
            'detail' => self::clip($detail, 200),
            'time' => $at->toRfc3339String(),
            'url' => Settings::baseUrl().$path,
        ]];
    }

    /** A stored time in the application's time zone; a missing one is now. */
    private static function time(?CarbonImmutable $time): CarbonImmutable
    {
        return ($time ?? CarbonImmutable::now())->setTimezone((string) config('app.timezone'));
    }
}
