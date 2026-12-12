<?php

namespace App\Booking;

use Carbon\CarbonImmutable;

/** A booking as Office Booking's answer gave it (checked against the contract). */
final readonly class Booking
{
    public function __construct(
        public string $id,
        public string $status,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $resourceName,
        public ?string $resourceLocation,
        public string $resourceType,
        public ?string $url,
    ) {}

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** The booking of an untrusted answer, or null when it is not as the contract says. A link that is not http(s) is dropped. */
    public static function parse(mixed $json): ?self
    {
        if (! OfficeBooking::isAnswer($json) || ! is_array($json['booking'] ?? null)) {
            return null;
        }
        $booking = $json['booking'];
        $id = OfficeBooking::id($booking['id'] ?? null);
        $status = $booking['status'] ?? null;
        $start = OfficeBooking::time($booking['start'] ?? null);
        $end = OfficeBooking::time($booking['end'] ?? null);
        $resource = is_array($booking['resource'] ?? null) ? $booking['resource'] : [];
        $name = Failure::plain($resource['name'] ?? null, PHP_INT_MAX);
        $type = $resource['type'] ?? null;
        $location = $resource['location'] ?? null;
        if ($id === null || ! in_array($status, ['active', 'cancelled'], true) || $start === null || $end === null
            || $name === null || mb_strlen($name) > 150 || ! in_array($type, OfficeResource::TYPES, true)
            || ($location !== null && (! is_string($location) || mb_strlen($location) > 150))) {
            return null;
        }

        return new self($id, $status, $start, $end, $name, $location === null ? null : Failure::plain($location), $type, OfficeBooking::webAddress($booking['url'] ?? null));
    }
}
