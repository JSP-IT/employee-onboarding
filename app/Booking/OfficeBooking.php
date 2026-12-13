<?php

namespace App\Booking;

use App\Oidc\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Office Booking's booking endpoints (JSP-IT Business Suite integration contract 1), called from the server with the
 * person's own access token at SUITE_BOOKING_URL: 5 seconds at most, redirects are not followed, and several days are
 * asked in parallel. The answers are not trusted: their contract, app, types and lengths are checked, and only http and
 * https addresses are kept as links.
 */
final class OfficeBooking
{
    public const APP = 'office-booking';

    /** Seconds to wait for Office Booking. */
    public const TIMEOUT = 5;

    private const ID = '/^[A-Za-z0-9_.:-]{1,80}$/';

    /**
     * The availability of resources of the type on each date (YYYY-MM-DD).
     *
     * @param  list<string>  $dates
     * @return array<string, Day|Failure>
     */
    public function availability(string $token, array $dates, string $type, string $locale): array
    {
        $responses = Http::pool(function (Pool $pool) use ($dates, $type, $token, $locale): array {
            $requests = [];
            foreach ($dates as $date) {
                $requests[] = self::request($pool->as($date), $token, $locale)
                    ->get($this->url('/api/suite/bookings/availability'), ['date' => $date, 'type' => $type]);
            }

            return $requests;
        });

        $days = [];
        foreach ($dates as $date) {
            $response = $responses[$date] ?? null;
            $days[$date] = self::ok($response)
                ? (Day::parse($response->json()) ?? Failure::of(Failure::INVALID))
                : Failure::fromResponse($response);
        }

        return $days;
    }

    /**
     * Books for each date: $bodies and $keys are the body and the Idempotency-Key of each date.
     *
     * @param  array<string, array<string, mixed>>  $bodies
     * @param  array<string, string>  $keys
     * @return array<string, Booking|Failure>
     */
    public function book(string $token, array $bodies, array $keys, string $locale): array
    {
        $responses = Http::pool(function (Pool $pool) use ($bodies, $keys, $token, $locale): array {
            $requests = [];
            foreach ($bodies as $date => $body) {
                $requests[] = self::request($pool->as((string) $date), $token, $locale)
                    ->withHeaders(['Idempotency-Key' => $keys[$date]])
                    ->post($this->url('/api/suite/bookings'), $body);
            }

            return $requests;
        });

        $results = [];
        foreach (array_keys($bodies) as $date) {
            $results[(string) $date] = self::booking($responses[(string) $date] ?? null);
        }

        return $results;
    }

    /** Cancels a booking; cancelling a cancelled one gives it as it is. */
    public function cancel(string $token, string $id, string $locale): Booking|Failure
    {
        try {
            $response = self::request(Http::withOptions([]), $token, $locale)->delete($this->url('/api/suite/bookings/'.rawurlencode($id)));
        } catch (Throwable) {
            return Failure::of(Failure::UNREACHABLE);
        }

        return self::booking($response);
    }

    /**
     * The bookings as they are now in Office Booking.
     *
     * @param  list<string>  $ids
     * @return array<string, Booking|Failure>
     */
    public function bookings(string $token, array $ids, string $locale): array
    {
        $responses = Http::pool(function (Pool $pool) use ($ids, $token, $locale): array {
            $requests = [];
            foreach ($ids as $id) {
                $requests[] = self::request($pool->as($id), $token, $locale)->get($this->url('/api/suite/bookings/'.rawurlencode($id)));
            }

            return $requests;
        });

        $results = [];
        foreach ($ids as $id) {
            $results[$id] = self::booking($responses[$id] ?? null);
        }

        return $results;
    }

    /** An id as the contract gives it (a string; a whole number is taken as one), or null. */
    public static function id(mixed $value): ?string
    {
        if (is_int($value) && $value > 0) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match(self::ID, $value) === 1 ? $value : null;
    }

    /** An RFC 3339 time with an offset, or null. */
    public static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** An absolute http or https address of at most 500 characters, or null. */
    public static function webAddress(mixed $url): ?string
    {
        if (! is_string($url) || mb_strlen($url) > 500 || preg_match('/[\s<>"\\\\]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
    }

    /** An answer of Office Booking under contract 1. */
    public static function isAnswer(mixed $json): bool
    {
        return is_array($json) && ($json['contract'] ?? null) === 1 && ($json['app'] ?? null) === self::APP;
    }

    private static function booking(mixed $response): Booking|Failure
    {
        if (! self::ok($response)) {
            return Failure::fromResponse($response);
        }

        return Booking::parse($response->json()) ?? Failure::of(Failure::INVALID);
    }

    /** @phpstan-assert-if-true Response $response */
    private static function ok(mixed $response): bool
    {
        return $response instanceof Response && in_array($response->status(), [200, 201], true);
    }

    /**
     * A call to another suite app with the person's token: JSON, in their language, 5 seconds at most, without following
     * redirects. Also used for Document Expiry Tracker (see App\Documents\NewcomerDocuments).
     */
    public static function request(PendingRequest $request, string $token, string $locale): PendingRequest
    {
        return $request->withToken($token)->acceptJson()->withHeaders(['Accept-Language' => $locale])
            ->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting();
    }

    private function url(string $path): string
    {
        return Settings::bookingUrl().$path;
    }
}
