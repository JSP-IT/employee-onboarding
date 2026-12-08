<?php

namespace App\Http\Controllers\Api;

use App\Models\Plan;
use App\Models\PlanStage;
use App\Models\PlanTask;
use App\Oidc\Settings;
use App\Onboarding\SuiteTasks;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/suite/tasks/targets and POST /api/suite/tasks: other apps of JSP-IT Business Suite, such as Meeting
 * Minutes, send tasks into the onboarding plans in progress that the person may add tasks to. Supervisors and
 * administrators only, as on the plan's page; employees get no targets and 403. See App\Onboarding\SuiteTasks.
 */
class SuiteTaskController extends SuiteController
{
    private const ID = '/^[A-Za-z0-9_.:-]{1,80}$/';

    public function targets(Request $request, SuiteTasks $tasks): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $locale = $this->locale($request);

        return $this->answer([
            'name' => __('app.name', [], $locale),
            'targets' => $tasks->targets($user)->map(fn (Plan $plan) => [
                'id' => 'plan:'.$plan->id,
                'title' => $plan->employee_name,
                'detail' => self::detail($plan, $locale),
            ])->values()->all(),
        ]);
    }

    public function store(Request $request, SuiteTasks $tasks): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if (! $user->canSupervise()) {
            return $this->error(403, 'no access');
        }

        $key = $request->header('Idempotency-Key');
        if ($key !== null && preg_match(self::ID, $key) !== 1) {
            return $this->error(400, 'invalid Idempotency-Key');
        }
        $input = $this->input($request);
        if (is_string($input)) {
            return $this->error(400, $input);
        }

        if ($key !== null && ($task = $tasks->earlier($user, $key)) !== null) {
            return $this->task($task, 200);
        }

        $plan = preg_match('/^plan:([1-9]\d{0,17})$/', $input['target'], $m) === 1 ? Plan::query()->find((int) $m[1]) : null;
        // A plan the person cannot open is unknown to them; one they can open but not add tasks to is not allowed.
        if ($plan === null || ! Gate::forUser($user)->allows('view', $plan)) {
            return $this->error(404, 'unknown target');
        }
        if (! $tasks->accepts($user, $plan)) {
            return $this->error(403, 'not allowed');
        }

        try {
            $task = $tasks->create($user, $plan, $input['title'], $input['detail'], $input['due'], $input['assignee'], $input['source'], $key,
                __('sso.tasks.stage', [], $this->locale($request)));
        } catch (UniqueConstraintViolationException $e) {
            // The same key from the same person at the same time: the other request created the task.
            $task = $key === null ? null : $tasks->earlier($user, $key);
            if ($task === null) {
                throw $e;
            }

            return $this->task($task, 200);
        }

        return $this->task($task, 201);
    }

    /** The target's detail: the plan's job title, its start date and the stage a new task goes into. */
    private static function detail(Plan $plan, string $locale): string
    {
        $stage = SuiteTasks::currentStage($plan);

        return implode(' · ', array_filter([
            $plan->job_title,
            __('sso.tasks.start', ['date' => Format::date($plan->start_date, $locale)], $locale),
            $stage instanceof PlanStage ? __('sso.tasks.stage_name', ['stage' => $stage->name], $locale) : null,
        ], fn (?string $part) => $part !== null && trim($part) !== ''));
    }

    private function task(PlanTask $task, int $status): JsonResponse
    {
        return $this->answer(['task' => [
            'id' => 'task:'.$task->id,
            'title' => $task->title,
            'url' => Settings::baseUrl().route('plans.show', $task->plan_id, false).'#task-'.$task->id,
            'assignee' => SuiteTasks::assigneeEmail($task),
        ]])->setStatusCode($status);
    }

    /**
     * The checked body, or the short reason why it is not valid. Unknown fields are ignored.
     *
     * @return array{target: string, title: string, detail: ?string, due: ?CarbonImmutable, assignee: ?string, source: array{app: string, title: ?string, url: ?string}|null}|string
     */
    private function input(Request $request): array|string
    {
        if (! $request->isJson()) {
            return 'expected Content-Type: application/json';
        }
        $body = json_decode($request->getContent());
        if (! $body instanceof \stdClass) {
            return 'the body must be a JSON object';
        }
        $body = (array) $body;

        $target = $body['target'] ?? null;
        if (! is_string($target) || preg_match(self::ID, $target) !== 1) {
            return 'invalid target';
        }
        $title = self::text($body['title'] ?? null, 160, true);
        if ($title === false || $title === null) {
            return 'invalid title';
        }
        $detail = self::text($body['detail'] ?? null, 2000);
        if ($detail === false) {
            return 'invalid detail';
        }
        $due = $body['due'] ?? null;
        if ($due !== null) {
            $due = self::date($due, (string) config('app.timezone'));
            if ($due === null || $due->year < 2000 || $due->year >= 2100) {
                return 'invalid due';
            }
        }
        $assignee = $body['assignee'] ?? null;
        if ($assignee !== null && (! is_string($assignee) || mb_strlen($assignee) > 254 || ($assignee !== '' && filter_var($assignee, FILTER_VALIDATE_EMAIL) === false))) {
            return 'invalid assignee';
        }
        $source = self::source($body['source'] ?? null);
        if ($source === false) {
            return 'invalid source';
        }

        return ['target' => $target, 'title' => $title, 'detail' => $detail, 'due' => $due, 'assignee' => $assignee === '' ? null : $assignee, 'source' => $source];
    }

    /** @return array{app: string, title: ?string, url: ?string}|false|null */
    private static function source(mixed $source): array|false|null
    {
        if ($source === null) {
            return null;
        }
        if (! $source instanceof \stdClass) {
            return false;
        }
        $source = (array) $source;
        $app = $source['app'] ?? null;
        $title = self::text($source['title'] ?? null, 200, true);
        $url = $source['url'] ?? null;
        if (! is_string($app) || preg_match('/^[a-z0-9-]{1,40}$/', $app) !== 1 || $title === false) {
            return false;
        }
        if ($url !== null && (! is_string($url) || ! self::webAddress($url))) {
            return false;
        }

        return ['app' => $app, 'title' => $title, 'url' => $url];
    }

    /** An absolute http or https address of at most 500 characters. */
    private static function webAddress(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return mb_strlen($url) <= 500 && in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('/[\s<>"]/', $url) !== 1;
    }

    /**
     * Text of at most $max characters after trimming: null when missing or empty, false when not valid. On one line,
     * the white space is collapsed.
     */
    private static function text(mixed $value, int $max, bool $oneLine = false): string|false|null
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $value = trim($oneLine ? (string) preg_replace('/\s+/u', ' ', $value) : str_replace("\r\n", "\n", $value));
        if (mb_strlen($value) > $max) {
            return false;
        }

        return $value === '' ? null : $value;
    }
}
