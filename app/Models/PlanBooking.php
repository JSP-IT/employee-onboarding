<?php

namespace App\Models;

use App\Casts\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A desk or room booked from Office Booking of JSP-IT Business Suite for one of a newcomer's first days (see
 * App\Booking\Workspace). Office Booking keeps the booking itself; this row remembers it for the plan's page.
 *
 * @property int $id
 * @property bool $demo
 * @property int $plan_id
 * @property CarbonImmutable $date
 * @property int $attempt Grows when the day's earlier booking was cancelled and a new one is made.
 * @property string $booking_id The booking's id in Office Booking.
 * @property string $resource_name
 * @property string|null $resource_location
 * @property string $resource_type desk or room
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string $status active or cancelled
 * @property string|null $url The booking's page in Office Booking (http or https).
 * @property int|null $booked_by_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Plan $plan
 * @property-read User|null $bookedBy
 */
class PlanBooking extends Model
{
    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'demo' => 'boolean',
            'date' => DateOnly::class,
            'attempt' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<User, $this> */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
