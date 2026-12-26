<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Oidc\InvalidToken;
use App\Oidc\LinkingRefused;
use App\Oidc\OidcClient;
use App\Oidc\ProviderUnavailable;
use App\Oidc\Settings;
use App\Oidc\UserLinker;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the JSP-IT Business Suite endpoints (integration contract 1) share: the person from the bearer access token, the
 * language from Accept-Language, the uncached JSON answers, the days and time zone of the feed and the agenda, and
 * their items. The endpoints are there only with single sign-on on.
 */
abstract class SuiteController extends Controller
{
    public const CONTRACT = 1;

    public const MAX_FEED_ITEMS = 50;

    public function __construct(private readonly OidcClient $oidc, private readonly UserLinker $linker) {}

    /** The person the access token belongs to, or the error response (401, 403 or 503) to give instead. */
    protected function person(Request $request): User|JsonResponse
    {
        abort_unless(Settings::enabled(), 404);

        $token = $request->bearerToken();
        if ($token === null || trim($token) === '') {
            return $this->error(401, 'missing bearer token', 'Bearer');
        }
        try {
            $claims = $this->oidc->verifyAccessToken(trim($token));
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
            $user = $this->linker->link($claims, $role);
        } catch (LinkingRefused) {
            return $this->error(403, 'no access');
        }
        if (! $user->is_active) {
            return $this->error(403, 'no access');
        }

        return $user;
    }

    /** The person of the token if they are an administrator, otherwise the error response (403 for other roles). */
    protected function administrator(Request $request): User|JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof User && ! $user->isAdmin()) {
            return $this->error(403, 'no access');
        }

        return $user;
    }

    /** The language for the labels: the best match of Accept-Language, or the application's default language. */
    protected function locale(Request $request): string
    {
        return (string) $request->getPreferredLanguage([config('app.locale'), ...array_diff(config('app.supported_locales'), [config('app.locale')])]);
    }

    /** @param array<string, mixed> $data */
    protected function answer(array $data): JsonResponse
    {
        return response()->json(['contract' => self::CONTRACT, 'app' => Settings::clientId(), ...$data])->header('Cache-Control', 'no-store');
    }

    /**
     * The day of the feed: `date` (YYYY-MM-DD) in the IANA time zone `tz`, by default today in the application's time
     * zone. Gives the start of the day in that zone, or the 400 response for an invalid date or time zone.
     */
    protected function day(Request $request): CarbonImmutable|JsonResponse
    {
        $zone = $this->zone($request);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }
        $day = self::date($request->query('date', CarbonImmutable::now($zone)->toDateString()), $zone);

        return $day ?? $this->error(400, 'invalid date');
    }

    /** The IANA time zone `tz`, by default the application's time zone, or the 400 response for an invalid one. */
    protected function zone(Request $request): string|JsonResponse
    {
        $zone = $request->query('tz', config('app.timezone'));
        if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return $this->error(400, 'invalid tz');
        }

        return $zone;
    }

    /** The start of the day $value (YYYY-MM-DD) in the time zone $zone, or null when $value is not such a date. */
    protected static function date(mixed $value, string $zone): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::parse($value, $zone)->startOfDay();
    }

    /**
     * The part of the day that has passed, for activity, as stored times (the application's time zone) to compare
     * with in queries; null when the day has not started yet.
     *
     * @return array{string, string}|null
     */
    protected static function passed(CarbonImmutable $day): ?array
    {
        $until = CarbonImmutable::now()->min($day->addDay()->subSecond());

        return $until->lessThan($day) ? null : [self::stored($day), self::stored($until)];
    }

    /** A time as stored in the database: in the application's time zone. */
    protected static function stored(CarbonImmutable $time): string
    {
        return $time->setTimezone((string) config('app.timezone'))->toDateTimeString();
    }

    /**
     * The items of the rows in the order of their sort keys (the time first), at most $max. When there are more, the
     * person's own items are kept before the others'.
     *
     * @param  list<array{sort: array<int, int|string>, item: array<string, mixed>}>  $rows
     * @return list<array<string, mixed>>
     */
    protected static function sorted(array $rows, int $max): array
    {
        $order = fn (array $a, array $b) => $a['sort'] <=> $b['sort'];
        usort($rows, $order);
        if (count($rows) > $max) {
            usort($rows, fn (array $a, array $b) => $b['item']['mine'] <=> $a['item']['mine']);
            $rows = array_slice($rows, 0, $max);
            usort($rows, $order);
        }

        return array_map(fn (array $row) => $row['item'], $rows);
    }

    /**
     * The feed answer: the items in the order of their sort keys (the time first), at most MAX_FEED_ITEMS.
     *
     * @param  list<array{sort: array<int, int|string>, item: array<string, mixed>}>  $rows
     */
    protected function feed(CarbonImmutable $day, array $rows): JsonResponse
    {
        return $this->answer(['date' => $day->toDateString(), 'items' => self::sorted($rows, self::MAX_FEED_ITEMS)]);
    }

    /**
     * An item of the feed. The times are given in the requested time zone; $path is the item's page in the application.
     *
     * @return array<string, mixed>
     */
    protected function feedItem(string $id, string $kind, CarbonImmutable $time, bool $allDay, string $title, ?string $detail, string $tone, string $path, bool $mine, ?CarbonImmutable $end = null): array
    {
        $item = ['id' => $id, 'kind' => $kind, 'time' => $time->toRfc3339String()];
        if ($end !== null) {
            $item['end'] = $end->toRfc3339String();
        }
        $item += ['allDay' => $allDay, 'title' => self::clip($title, 160)];
        if ($detail !== null && trim($detail) !== '') {
            $item['detail'] = self::clip($detail, 200);
        }

        return $item + ['tone' => $tone, 'url' => Settings::baseUrl().$path, 'mine' => $mine];
    }

    /** Plain text on one line, at most $max characters. */
    protected static function clip(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    /**
     * An error in the shape of the JSP-IT interoperability standard: {"error", "message"}, the code from the status
     * (and the challenge for 401).
     */
    protected function error(int $status, string $message, ?string $challenge = null): JsonResponse
    {
        $code = match ($status) {
            400 => 'validation',
            401 => str_contains((string) $challenge, 'invalid_token') ? 'invalid_token' : 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            503 => 'unavailable',
            default => 'error',
        };
        $response = response()->json(['error' => $code, 'message' => $message], $status)->header('Cache-Control', 'no-store');

        return $challenge === null ? $response : $response->header('WWW-Authenticate', $challenge);
    }
}
