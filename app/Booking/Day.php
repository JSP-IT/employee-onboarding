<?php

namespace App\Booking;

/** Office Booking's availability for one day: whether the office is open then and the resources it listed. */
final readonly class Day
{
    /** At most this many resources in an answer, as the contract says. */
    public const MAX_RESOURCES = 200;

    /** @param list<OfficeResource> $resources */
    public function __construct(public bool $open, public array $resources) {}

    /** The day of an untrusted availability answer, or null when it is not as the contract says. */
    public static function parse(mixed $json): ?self
    {
        if (! OfficeBooking::isAnswer($json) || ! is_array($json['resources'] ?? null) || ! array_is_list($json['resources'])
            || count($json['resources']) > self::MAX_RESOURCES) {
            return null;
        }
        $start = $json['start'] ?? null;
        $end = $json['end'] ?? null;
        if (($start !== null && OfficeBooking::time($start) === null) || ($end !== null && OfficeBooking::time($end) === null)) {
            return null;
        }
        $resources = [];
        foreach ($json['resources'] as $item) {
            $resource = OfficeResource::parse($item);
            if ($resource === null) {
                return null;
            }
            $resources[] = $resource;
        }

        return new self($start !== null && $end !== null, $resources);
    }
}
