<?php

namespace App\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/suite/agenda?from=YYYY-MM-DD&to=YYYY-MM-DD&tz=<IANA zone>: the agenda items of the feed for every day from
 * `from` to `to` (at most 92 days), for the calendars of JSP-IT Business Suite. The items and their ids are the same as in
 * the feed of each day (see AgendaItems), so a client can merge the two. Without `scope=all` the others' tasks and the
 * confirmations are left out, as in a personal calendar.
 */
class SuiteAgendaController extends SuiteController
{
    use AgendaItems;

    public const MAX_DAYS = 92;

    public const MAX_ITEMS = 500;

    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $zone = $this->zone($request);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }
        $from = self::date($request->query('from'), $zone);
        if ($from === null) {
            return $this->error(400, 'invalid from');
        }
        $to = self::date($request->query('to'), $zone);
        if ($to === null) {
            return $this->error(400, 'invalid to');
        }
        // Counted in calendar days, so that a daylight saving change does not matter.
        $days = (int) CarbonImmutable::parse($from->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($to->toDateString(), 'UTC'), false) + 1;
        if ($days < 1) {
            return $this->error(400, 'to is before from');
        }
        if ($days > self::MAX_DAYS) {
            return $this->error(400, 'range longer than '.self::MAX_DAYS.' days');
        }

        // Sorted by time, then by id.
        $rows = array_map(
            fn (array $row) => ['sort' => [$row['sort'][0], $row['item']['id']], 'item' => $row['item']],
            $this->agenda($user, $from, $to, $this->locale($request), $request->query('scope') === 'all'),
        );

        return $this->answer([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'items' => self::sorted($rows, self::MAX_ITEMS),
        ]);
    }
}
