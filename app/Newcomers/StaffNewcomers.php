<?php

namespace App\Newcomers;

use App\Booking\Failure;
use App\Booking\OfficeBooking;
use App\Models\Plan;
use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Support\SuiteApps;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The new people of Staff Manager of Business Suite (SUITE_NEWCOMERS_URL), offered for an onboarding plan (integration
 * contract 1, GET /api/suite/newcomers). The call is made as for Office Booking (App\Booking\OfficeBooking): from the
 * server with the signed-in person's own access token, 5 seconds at most, without following redirects; the answer is
 * checked and shown as plain text. Staff Manager gives a supervisor their own reports and an administrator everyone.
 *
 * Nothing is stored before a person makes a plan. The plan keeps the id of the person there, so that each has one plan.
 */
final class StaffNewcomers
{
    /** The app that has the people. */
    public const APP = 'staff-manager';

    public const PATH = '/api/suite/newcomers';

    /** People who started this many days ago at most are still offered. */
    public const DAYS_BACK = 30;

    /** People who start in this many days at most are offered. */
    public const DAYS_AHEAD = 180;

    public const MAX = 200;

    public function __construct(private readonly SessionTokens $tokens) {}

    /** The app's name in the language of the page. */
    public static function appName(): string
    {
        return SuiteApps::name(self::APP);
    }

    public function list(Request $request): NewcomerList
    {
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return new NewcomerList(Failure::SIGN_IN);
        }
        $today = CarbonImmutable::today();
        try {
            $response = OfficeBooking::request(Http::withOptions([]), $token, app()->getLocale())->get(Settings::newcomersUrl().self::PATH, [
                'from' => $today->subDays(self::DAYS_BACK)->toDateString(),
                'to' => $today->addDays(self::DAYS_AHEAD)->toDateString(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Staff Manager is not reachable.', ['error' => $e::class]);

            return new NewcomerList(Failure::UNREACHABLE);
        }
        if ($response->status() !== 200) {
            return new NewcomerList(Failure::fromResponse($response)->kind);
        }
        $list = self::parse($response->json());
        if ($list === null) {
            Log::warning('The answer about new people does not have the expected shape.');

            return new NewcomerList(Failure::INVALID);
        }

        return $list;
    }

    /** The answer, or null when its shape is wrong. One person of a wrong shape makes it wrong: nobody is left out quietly. */
    public static function parse(mixed $json): ?NewcomerList
    {
        if (! is_array($json) || ($json['contract'] ?? null) !== 1 || ($json['app'] ?? null) !== self::APP || ! is_array($json['items'] ?? null) || ! array_is_list($json['items'])
            || count($json['items']) > self::MAX) {
            return null;
        }
        $people = [];
        foreach ($json['items'] as $item) {
            $person = Newcomer::parse($item, self::APP);
            if ($person === null || isset($people[$person->id])) {
                return null;
            }
            $people[$person->id] = $person;
        }

        return new NewcomerList(NewcomerList::OK, array_values($people), ($json['more'] ?? false) === true);
    }

    /**
     * The plans that have been made for the people, by the person's id there.
     *
     * @param  list<Newcomer>  $people
     * @return Collection<string, Plan>
     */
    public static function plans(array $people): Collection
    {
        /** @var Collection<string, Plan> */
        return Plan::query()->where('source_app', self::APP)->whereIn('source_id', array_map(fn (Newcomer $p) => $p->id, $people))->get()->keyBy('source_id');
    }

    /** The plan that has been made for the person, if there is one. */
    public static function planFor(string $app, string $id): ?Plan
    {
        return Plan::query()->where('source_app', $app)->where('source_id', $id)->first();
    }

    /**
     * Plans that were made by hand and can be of the same person: of the same account or name. Only those that the user
     * may change, because choosing one connects it.
     *
     * @param  Collection<int, Plan>  $unconnected  See unconnected().
     * @return Collection<int, Plan>
     */
    public static function alike(Newcomer $person, Collection $unconnected): Collection
    {
        $email = Str::lower($person->email);
        $name = self::plainName($person->name);

        return $unconnected->filter(fn (Plan $plan) => self::plainName($plan->employee_name) === $name
            || ($email !== '' && $plan->employee !== null && Str::lower($plan->employee->email) === $email))->values();
    }

    /** @return Collection<int, Plan> */
    public static function unconnected(User $user): Collection
    {
        return Plan::query()->visibleTo($user)->whereNull('source_id')->with('employee')->orderByDesc('start_date')->get()
            ->filter(fn (Plan $plan) => $user->can('manages', $plan))->values();
    }

    private static function plainName(string $name): string
    {
        return Str::lower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }

    /** The account here of the person's supervisor, when it may supervise. */
    public static function supervisor(Newcomer $person): ?User
    {
        return $person->supervisorEmail === '' ? null : User::query()->supervisors()->where('email', Str::lower($person->supervisorEmail))->first();
    }

    /**
     * The fields of a plan for the person. The accounts are found by email address. Supervisors make plans of their own;
     * an administrator gets the person's supervisor when they have an account that may supervise.
     */
    public static function draft(Newcomer $person, User $user): Plan
    {
        $account = $person->email === '' ? null : User::query()->where('is_active', true)->where('email', Str::lower($person->email))->first();
        $supervisor = $user->isAdmin() ? self::supervisor($person) : null;

        return new Plan([
            'employee_name' => $person->name,
            'employee_user_id' => $account?->id,
            'job_title' => $person->jobTitle,
            'team' => $person->team,
            'start_date' => $person->start,
            'supervisor_id' => $supervisor->id ?? $user->id,
        ]);
    }
}
