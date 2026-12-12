<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A fake Office Booking for the tests: its booking endpoints (integration contract 1) answered by Http::fake() at
 * SUITE_BOOKING_URL, with a few desks and a room, days when they are taken or the office is closed, and failures per
 * day. Nothing goes to the network. Install it after FakeOidcProvider.
 */
final class FakeOfficeBooking
{
    public const URL = 'http://office-booking.test:8080';

    public const PUBLIC_URL = 'https://booking.example.test';

    /** @var list<Request> */
    public array $requests = [];

    /** @var array<string, array{0: string, 1: string, 2: string|null, 3: int|null}> id => [name, type, location, capacity] */
    public array $resources = [
        '3' => ['Meeting room Aalto', 'room', '2nd floor', 8],
        '11' => ['Desk 1', 'desk', 'Open office', null],
        '12' => ['Desk 2', 'desk', 'Open office', null],
        '13' => ['Desk 3', 'desk', 'Quiet room', 1],
    ];

    /** @var array<string, list<string>> date => the ids of the resources taken that day */
    public array $taken = [];

    /** @var list<string> The days when the office is closed. */
    public array $closed = [];

    /** @var array<string, mixed> date => the answer to a booking for that day instead of booking */
    public array $failures = [];

    /** @var (Closure(Request): mixed)|null Answers instead of the fake when it gives something other than null. */
    public ?Closure $override = null;

    /** @var array<string, array<string, mixed>> The bookings made, by id. */
    public array $bookings = [];

    /** @var array<string, string> The booking ids by idempotency key. */
    public array $keys = [];

    public static function install(): self
    {
        config(['oidc.booking_url' => self::URL]);
        $fake = new self;
        Http::fake(fn (Request $request) => str_starts_with($request->url(), self::URL.'/') ? $fake->handle($request) : null);

        return $fake;
    }

    /** @return list<Request> The requests with this method whose path starts with $path. */
    public function sent(string $method, string $path): array
    {
        return array_values(array_filter($this->requests, fn (Request $r) => $r->method() === $method && str_starts_with((string) parse_url($r->url(), PHP_URL_PATH), $path)));
    }

    private function handle(Request $request): mixed
    {
        $this->requests[] = $request;
        if ($this->override !== null && ($answer = ($this->override)($request)) !== null) {
            return $answer;
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($request->method() === 'GET' && $path === '/api/suite/bookings/availability') {
            return $this->availability((string) $query['date'], isset($query['type']) ? (string) $query['type'] : null);
        }
        if ($request->method() === 'POST' && $path === '/api/suite/bookings') {
            return $this->book($request);
        }
        if (preg_match('#^/api/suite/bookings/([^/]+)$#', $path, $m) === 1 && isset($this->bookings[$m[1]])) {
            if ($request->method() === 'DELETE') {
                $this->bookings[$m[1]]['status'] = 'cancelled';
                $this->bookings[$m[1]]['version']++;
            }

            return $this->answer($m[1], 200);
        }
        if (preg_match('#^/api/suite/bookings/([^/]+)$#', $path) === 1) {
            return Http::response(['error' => 'not_found', 'message' => 'Booking not found.'], 404);
        }

        return Http::response(['message' => 'Not Found'], 404);
    }

    private function availability(string $date, ?string $type): mixed
    {
        $closed = in_array($date, $this->closed, true);
        $resources = [];
        foreach ($this->resources as $id => [$name, $kind, $location, $capacity]) {
            if ($type !== null && $kind !== $type) {
                continue;
            }
            $taken = in_array((string) $id, $this->taken[$date] ?? [], true);
            $resources[] = [
                'id' => (string) $id, 'name' => $name, 'type' => $kind, 'location' => $location, 'capacity' => $capacity,
                'available' => ! $closed && ! $taken,
                'reason' => $closed ? 'closed' : ($taken ? 'booked' : null),
                'message' => $closed ? 'Closed.' : ($taken ? 'Already booked.' : null),
            ];
        }

        return Http::response([
            'contract' => 1, 'app' => 'office-booking',
            'start' => $closed ? null : $date.'T08:00:00+02:00', 'end' => $closed ? null : $date.'T16:00:00+02:00',
            'resources' => $resources,
        ]);
    }

    private function book(Request $request): mixed
    {
        $key = $request->header('Idempotency-Key')[0] ?? null;
        if ($key !== null && isset($this->keys[$key])) {
            return $this->answer($this->keys[$key], 200, ['Idempotent-Replayed' => 'true']);
        }
        $date = (string) $request['date'];
        if (array_key_exists($date, $this->failures)) {
            return $this->failures[$date];
        }
        $resource = (string) $request['resource'];
        if (! isset($this->resources[$resource])) {
            return Http::response(['error' => 'not_found', 'message' => 'Resource not found.'], 404);
        }
        if (in_array($resource, $this->taken[$date] ?? [], true)) {
            return Http::response(['error' => 'not_bookable', 'reason' => 'booked', 'message' => 'Already booked.'], 409);
        }
        $id = (string) (100 + count($this->bookings) + 1);
        [$name, $type, $location] = $this->resources[$resource];
        $this->bookings[$id] = [
            'id' => $id, 'version' => 1, 'status' => 'active', 'title' => $request['title'],
            'start' => $date.'T08:00:00+02:00', 'end' => $date.'T16:00:00+02:00',
            'resource' => ['id' => $resource, 'name' => $name, 'type' => $type, 'location' => $location],
            'url' => self::PUBLIC_URL.'/bookings/'.$id,
        ];
        $this->taken[$date][] = $resource;
        if ($key !== null) {
            $this->keys[$key] = $id;
        }

        return $this->answer($id, 201);
    }

    /** @param array<string, string> $headers */
    private function answer(string $id, int $status, array $headers = []): mixed
    {
        $booking = $this->bookings[$id];

        return Http::response(['contract' => 1, 'app' => 'office-booking', 'booking' => $booking], $status, ['ETag' => '"'.$booking['version'].'"'] + $headers);
    }
}
