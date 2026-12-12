<?php

namespace App\Booking;

/** A room, desk or shared resource of Office Booking, as its availability answer gave it (checked, see Day). */
final readonly class OfficeResource
{
    public const TYPES = ['room', 'desk', 'shared'];

    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public ?string $location,
        public ?int $capacity,
        public bool $available,
    ) {}

    /** The resource of an untrusted answer, or null when anything in it is not as the contract says. */
    public static function parse(mixed $item): ?self
    {
        if (! is_array($item)) {
            return null;
        }
        $id = OfficeBooking::id($item['id'] ?? null);
        $name = Failure::plain($item['name'] ?? null, PHP_INT_MAX);
        $type = $item['type'] ?? null;
        $location = $item['location'] ?? null;
        $capacity = $item['capacity'] ?? null;
        $available = $item['available'] ?? null;
        if ($id === null || $name === null || mb_strlen($name) > 150 || ! in_array($type, self::TYPES, true) || ! is_bool($available)
            || ($location !== null && (! is_string($location) || mb_strlen($location) > 150))
            || ($capacity !== null && (! is_int($capacity) || $capacity < 1 || $capacity > 100000))) {
            return null;
        }

        return new self($id, $name, $type, $location === null ? null : Failure::plain($location), $capacity, $available);
    }
}
