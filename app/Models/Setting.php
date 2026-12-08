<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Application-wide settings, stored in a single row.
 *
 * @property int $id
 * @property bool $demo The example data of JSP-IT Business Suite filled in the empty organisation name.
 * @property string|null $organization_name
 * @property int $due_soon_days
 * @property int $retention_months
 * @property CarbonImmutable|null $last_purge_at
 * @property string|null $suite_import_id The `exportId` of the last suite import (see App\Transfer\SuiteImport).
 * @property CarbonImmutable|null $suite_imported_at
 */
#[Fillable(['organization_name', 'due_soon_days', 'retention_months'])]
class Setting extends Model
{
    protected function casts(): array
    {
        return ['demo' => 'boolean', 'due_soon_days' => 'integer', 'retention_months' => 'integer', 'last_purge_at' => 'immutable_datetime', 'suite_imported_at' => 'immutable_datetime'];
    }

    public static function current(): self
    {
        return self::query()->find(1) ?? self::query()->forceCreate(['id' => 1, 'due_soon_days' => 3, 'retention_months' => 24]);
    }
}
