<?php

namespace App\Booking;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanBooking;
use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Onboarding\WorkingDays;
use App\Support\IsolatedMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * A desk or room for a newcomer's first days, booked from Office Booking of JSP-IT Business Suite on the plan's page.
 * Only for people who may change the plan (its supervisor and administrators) and only while the onboarding is in
 * progress; only with single sign-on and SUITE_BOOKING_URL. Every call uses the person's own access token, so Office
 * Booking applies their own rights and the bookings are theirs.
 *
 * One booking is made per working day, with the Idempotency-Key employee-onboarding:plan:<plan>:<date>:<n>, where n
 * grows when the day's earlier booking was cancelled. The days that were booked are kept when others fail.
 */
final class Workspace
{
    public const TYPES = ['desk', 'room'];

    public const DEFAULT_DAYS = 3;

    public const MAX_DAYS = 5;

    /** At most this many bookings are checked against Office Booking when the page is opened, once a minute. */
    private const REFRESH_LIMIT = 10;

    public function __construct(private readonly OfficeBooking $office, private readonly SessionTokens $tokens) {}

    /** Whether the person may book for the plan here. */
    public static function allowed(User $user, Plan $plan): bool
    {
        return Settings::bookingEnabled() && $plan->status === PlanStatus::Active && Gate::forUser($user)->allows('update', $plan);
    }

    /**
     * $count working days (Monday to Friday) from $first; a first day on a weekend moves to the next Monday.
     *
     * @return list<CarbonImmutable>
     */
    public static function days(CarbonImmutable $first, int $count): array
    {
        $first = $first->isWeekend() ? WorkingDays::shift($first, 1) : $first->startOfDay();

        return array_map(fn (int $offset) => WorkingDays::shift($first, $offset), range(0, max(1, $count) - 1));
    }

    /** The first day suggested: the plan's start date, or today for a plan that has started. */
    public static function firstDay(Plan $plan): CarbonImmutable
    {
        return $plan->start_date->max(CarbonImmutable::today());
    }

    /**
     * What the plan's page shows: the bookings, the form and, when the form was sent, the resources that are free on
     * every chosen day.
     *
     * @return array<string, mixed>
     */
    public function panel(Request $request, Plan $plan): array
    {
        $this->refresh($request, $plan);
        $form = ['type' => 'desk', 'from' => self::firstDay($plan)->toDateString(), 'days' => (string) self::DEFAULT_DAYS];
        $errors = [];
        $search = null;
        if ($request->query->has('workspace_type')) {
            [$form, $errors] = self::form($request);
            if ($errors === []) {
                $search = $this->search($request, $form['type'], self::days(CarbonImmutable::parse($form['from']), (int) $form['days']));
            }
        }

        return [
            'off' => false,
            'bookings' => $plan->bookings()->get(),
            'form' => $form,
            'errors' => $errors,
            'search' => $search,
            'signedIn' => SessionTokens::has($request),
            'signInUrl' => route('oidc.login', ['next' => $request->getRequestUri()]),
            'today' => CarbonImmutable::today()->toDateString(),
        ];
    }

    /**
     * What the plan's page shows in isolated mode: the bookings made earlier, with their links and as they were last
     * known, and no form. Null when there are none.
     *
     * @return array<string, mixed>|null
     */
    public static function kept(User $user, Plan $plan): ?array
    {
        $bookings = IsolatedMode::on() && Gate::forUser($user)->allows('update', $plan) ? $plan->bookings()->get() : null;

        return $bookings === null || $bookings->isEmpty() ? null : ['off' => true, 'bookings' => $bookings, 'errors' => [], 'search' => null];
    }

    /**
     * The form's values and the errors by field.
     *
     * @return array{0: array{type: string, from: string, days: string}, 1: array<string, string>}
     */
    private static function form(Request $request): array
    {
        $value = fn (string $key) => is_string($request->query($key)) ? trim((string) $request->query($key)) : '';
        $form = ['type' => $value('workspace_type'), 'from' => $value('workspace_from'), 'days' => $value('workspace_days')];
        $errors = [];
        if (! in_array($form['type'], self::TYPES, true)) {
            $errors['type'] = __('workspace.form.type_invalid');
        }
        $from = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $form['from'], $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? CarbonImmutable::parse($form['from']) : null;
        if ($from === null || $from->lt(CarbonImmutable::today()) || $from->year >= 2100) {
            $errors['from'] = __('workspace.form.from_invalid');
        }
        if (preg_match('/^[1-9]$/', $form['days']) !== 1 || (int) $form['days'] > self::MAX_DAYS) {
            $errors['days'] = __('workspace.form.days_invalid', ['max' => self::MAX_DAYS]);
        }

        return [$form, $errors];
    }

    /**
     * Asks Office Booking for each day in parallel. The answer: the failure to show, or the resources of the type free
     * on every day that the office is open, and the days when it is closed.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array{failure: string, signIn: bool}|array{type: string, dates: list<string>, closed: list<string>, resources: list<OfficeResource>}
     */
    private function search(Request $request, string $type, array $days): array
    {
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return ['failure' => __('workspace.errors.sign_in'), 'signIn' => true];
        }
        $dates = array_map(fn (CarbonImmutable $day) => $day->toDateString(), $days);
        $answers = $this->office->availability($token, $dates, $type, app()->getLocale());

        $failures = array_values(array_filter($answers, fn (Day|Failure $answer) => $answer instanceof Failure));
        if ($failures !== []) {
            $order = [Failure::SIGN_IN, Failure::FORBIDDEN, Failure::UNSUPPORTED];
            usort($failures, fn (Failure $a, Failure $b) => (array_search($a->kind, $order, true) === false ? 9 : array_search($a->kind, $order, true))
                <=> (array_search($b->kind, $order, true) === false ? 9 : array_search($b->kind, $order, true)));

            return ['failure' => $failures[0]->message(), 'signIn' => $failures[0]->needsSignIn()];
        }

        $open = [];
        $closed = [];
        $free = null;
        foreach ($answers as $date => $day) {
            /** @var Day $day */
            if (! $day->open) {
                $closed[] = (string) $date;

                continue;
            }
            $open[] = (string) $date;
            $available = array_filter($day->resources, fn (OfficeResource $r) => $r->available && $r->type === $type);
            $ids = array_map(fn (OfficeResource $r) => $r->id, $available);
            $free = $free === null ? array_values($available) : array_values(array_filter($free, fn (OfficeResource $r) => in_array($r->id, $ids, true)));
        }

        return ['type' => $type, 'dates' => $open, 'closed' => $closed, 'resources' => $free ?? []];
    }

    /**
     * Books the resource for each date, one booking per day, and keeps what succeeded. A day that already has an active
     * booking is left as it is.
     *
     * @param  list<string>  $dates
     * @return array{signIn: bool, booked: array<string, string>, failed: array<string, string>, skipped: array<string, string>, retry: array{type: string, resource: string, dates: list<string>}|null}
     */
    public function book(Request $request, Plan $plan, string $type, string $resource, array $dates): array
    {
        $outcome = ['signIn' => false, 'booked' => [], 'failed' => [], 'skipped' => [], 'retry' => null];
        $token = $this->tokens->accessToken($request);
        /** @var User $user */
        $user = $request->user();
        if ($token === null) {
            return ['signIn' => true] + $outcome;
        }

        /** @var Collection<string, Collection<int, PlanBooking>> $existing */
        $existing = $plan->bookings()->whereIn('date', $dates)->get()->groupBy(fn (PlanBooking $b) => $b->date->toDateString());
        $bodies = [];
        $keys = [];
        $attempts = [];
        foreach ($dates as $date) {
            $rows = $existing->get($date) ?? collect();
            $active = $rows->first(fn (PlanBooking $b) => $b->isActive());
            if ($active instanceof PlanBooking) {
                $outcome['skipped'][$date] = __('workspace.already_booked', ['resource' => $active->resource_name]);

                continue;
            }
            $attempts[$date] = (int) $rows->max('attempt') + 1;
            $keys[$date] = Settings::clientId().':plan:'.$plan->id.':'.$date.':'.$attempts[$date];
            $bodies[$date] = self::body($plan, $type, $resource, $date);
        }

        $results = $bodies === [] ? [] : $this->office->book($token, $bodies, $keys, app()->getLocale());
        foreach ($results as $date => $result) {
            if ($result instanceof Booking) {
                $this->remember($plan, $date, $attempts[$date], $result, $user);
                if ($result->isActive()) {
                    $outcome['booked'][$date] = $result->resourceName;
                } else {
                    // The key gave a booking made earlier that has since been cancelled: the next try is a new one.
                    $outcome['failed'][$date] = Failure::of(Failure::CANCELLED)->message();
                }
            } else {
                $outcome['failed'][$date] = $result->message();
                $outcome['signIn'] = $outcome['signIn'] || $result->needsSignIn();
            }
        }
        ksort($outcome['booked']);
        ksort($outcome['failed']);
        if ($outcome['failed'] !== []) {
            $outcome['retry'] = ['type' => $type, 'resource' => $resource, 'dates' => array_map('strval', array_keys($outcome['failed']))];
        }

        return $outcome;
    }

    /**
     * Cancels the booking in Office Booking and keeps its new state.
     *
     * @return array{ok: bool, signIn: bool, message: string}
     */
    public function cancel(Request $request, PlanBooking $booking): array
    {
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return ['ok' => false, 'signIn' => true, 'message' => __('workspace.errors.sign_in')];
        }
        $result = $this->office->cancel($token, $booking->booking_id, app()->getLocale());
        if ($result instanceof Booking) {
            $this->update($booking, $result);

            return ['ok' => true, 'signIn' => false, 'message' => __('workspace.cancelled', ['resource' => $booking->resource_name])];
        }
        // The person's own booking that Office Booking no longer has is no longer theirs to cancel.
        if ($result->kind === Failure::NOT_FOUND && $booking->booked_by_id !== null && (int) $booking->booked_by_id === (int) $request->user()?->id) {
            $booking->forceFill(['status' => PlanBooking::CANCELLED])->save();

            return ['ok' => true, 'signIn' => false, 'message' => __('workspace.gone', ['resource' => $booking->resource_name])];
        }
        $message = $result->kind === Failure::NOT_FOUND ? __('workspace.errors.not_yours') : $result->message();

        return ['ok' => false, 'signIn' => $result->needsSignIn(), 'message' => __('workspace.cancel_failed', ['message' => $message])];
    }

    /**
     * Brings the person's own upcoming bookings up to date with Office Booking, at most once a minute per plan and
     * person, so that one cancelled there shows as cancelled. Nothing is changed when Office Booking cannot tell.
     */
    private function refresh(Request $request, Plan $plan): void
    {
        $user = $request->user();
        if (! $user instanceof User || ! SessionTokens::has($request)) {
            return;
        }
        $rows = $plan->bookings()->where('status', PlanBooking::ACTIVE)->where('booked_by_id', $user->id)
            ->where('date', '>=', CarbonImmutable::today()->toDateString())->limit(self::REFRESH_LIMIT)->get();
        if ($rows->isEmpty() || ! Cache::add('plan-bookings.refresh.'.$plan->id.'.'.$user->id, true, 60)) {
            return;
        }
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return;
        }
        $results = $this->office->bookings($token, $rows->pluck('booking_id')->unique()->values()->all(), app()->getLocale());
        foreach ($rows as $row) {
            $result = $results[$row->booking_id] ?? null;
            if ($result instanceof Booking) {
                $this->update($row, $result);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function body(Plan $plan, string $type, string $resource, string $date): array
    {
        $name = $plan->employee_name;

        return [
            'resource' => $resource,
            'date' => $date,
            'title' => self::clip(__('workspace.booking_title.'.$type, ['name' => $name]), 150),
            'notes' => self::clip(__('workspace.booking_notes', ['name' => $name]), 1000),
            'private' => false,
            'source' => [
                'app' => Settings::clientId(),
                'title' => self::clip(__('workspace.source_title', ['name' => $name]), 200),
                'url' => Settings::baseUrl().route('plans.show', $plan, false),
            ],
        ];
    }

    private function remember(Plan $plan, string $date, int $attempt, Booking $booking, User $user): void
    {
        $row = new PlanBooking;
        $row->forceFill(['plan_id' => $plan->id, 'date' => $date, 'attempt' => $attempt, 'booked_by_id' => $user->id]);
        $this->fill($row, $booking);
        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // The same day and attempt from a request sent at the same time: that one kept it.
        }
    }

    private function update(PlanBooking $row, Booking $booking): void
    {
        $this->fill($row, $booking);
        $row->save();
    }

    private function fill(PlanBooking $row, Booking $booking): void
    {
        $zone = (string) config('app.timezone');
        $row->forceFill([
            'booking_id' => $booking->id,
            'resource_name' => $booking->resourceName,
            'resource_location' => $booking->resourceLocation,
            'resource_type' => in_array($booking->resourceType, self::TYPES, true) ? $booking->resourceType : ($row->resource_type ?? 'desk'),
            'starts_at' => $booking->start->setTimezone($zone),
            'ends_at' => $booking->end->setTimezone($zone),
            'status' => $booking->isActive() ? PlanBooking::ACTIVE : PlanBooking::CANCELLED,
            'url' => $booking->url,
        ]);
    }

    private static function clip(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
