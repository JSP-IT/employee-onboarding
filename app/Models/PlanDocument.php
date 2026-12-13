<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Support\SuiteApps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a newcomer's expiring documents, such as a work permit or a driving licence, added to Document Expiry Tracker
 * of JSP-IT Business Suite (see App\Documents\NewcomerDocuments). That app keeps the document; this row remembers it
 * for the plan's page with the title, address, expiry date and status that the app told, shown as plain text.
 *
 * @property int $id
 * @property bool $demo
 * @property int $plan_id
 * @property string $app
 * @property string $document_id The document's id in the other app.
 * @property string $title
 * @property string|null $url The document's page in the other app (http or https).
 * @property string|null $status valid, expiring, expired, no_expiry or archived; null until the app has told it.
 * @property CarbonImmutable|null $expiry_on
 * @property CarbonImmutable|null $renewed_on
 * @property CarbonImmutable|null $status_checked_at
 * @property string|null $idempotency_key
 * @property int|null $added_by_id
 * @property CarbonImmutable $added_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Plan $plan
 * @property-read User|null $addedBy
 */
class PlanDocument extends Model
{
    public const VALID = 'valid';

    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const NO_EXPIRY = 'no_expiry';

    public const ARCHIVED = 'archived';

    public const STATUSES = [self::VALID, self::EXPIRING, self::EXPIRED, self::NO_EXPIRY, self::ARCHIVED];

    protected function casts(): array
    {
        return [
            'demo' => 'boolean',
            'expiry_on' => DateOnly::class,
            'renewed_on' => DateOnly::class,
            'status_checked_at' => 'immutable_datetime',
            'added_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_id');
    }

    /** The name of the app that tracks the document. */
    public function appName(): string
    {
        return SuiteApps::name($this->app);
    }

    /**
     * The status to show on the day: as the app last told it, except that a document whose expiry date has passed since
     * is expired, whether or not the app was asked again.
     */
    public function statusOn(CarbonImmutable $today): ?string
    {
        if (in_array($this->status, [self::VALID, self::EXPIRING], true) && $this->expiry_on !== null && $this->expiry_on->toDateString() < $today->toDateString()) {
            return self::EXPIRED;
        }

        return $this->status;
    }
}
