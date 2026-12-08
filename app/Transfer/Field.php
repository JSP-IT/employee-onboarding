<?php

namespace App\Transfer;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Support\Str;

/**
 * A column of the suite export (see SuiteExport), described by a short spec: the type and its limits, for example
 * `string:200`, `?date`, `?ref:partners` or `?user`. A leading `?` allows null.
 *
 * The key in the export document is the column in camelCase. A user column holds the user's ref instead of an id, so
 * its key drops the `_id` (`owner_id` → `owner`, `created_by` → `createdBy`).
 *
 * Types: `string:<max>` (not blank), `text:<max>` (may be blank), `int:<min>:<max>`, `bool`, `date` (YYYY-MM-DD),
 * `datetime` (RFC 3339, exported in UTC), `decimal:<digits>:<scale>` (a decimal string, not negative), `in:<a>:<b>…`,
 * `enum:<class>`, `email:<max>`, `url:<max>` (http or https), `user` (a ref of the document's users) and `ref:<key>`
 * (the id of a record in data.<key>).
 */
final class Field
{
    /** @param list<string> $args */
    private function __construct(
        public readonly string $column,
        public readonly string $key,
        public readonly string $type,
        public readonly bool $nullable,
        private readonly array $args,
    ) {}

    public static function parse(string $column, string $spec): self
    {
        $parts = explode(':', ltrim($spec, '?'));
        $type = array_shift($parts);
        $key = Str::camel($type === 'user' ? (string) preg_replace('/_id$/', '', $column) : $column);

        return new self($column, $key, $type, str_starts_with($spec, '?'), $parts);
    }

    /** The table a `ref` field points to (its key in data), or null for other types. */
    public function target(): ?string
    {
        return $this->type === 'ref' ? $this->args[0] : null;
    }

    /**
     * A stored value as it is exported. User columns are turned into refs by the caller.
     */
    public function export(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($this->type) {
            'int', 'ref' => (int) $value,
            'bool' => (bool) $value,
            'date' => substr((string) $value, 0, 10),
            'datetime' => CarbonImmutable::parse((string) $value, self::zone())->utc()->format('Y-m-d\TH:i:s\Z'),
            'decimal' => (string) BigDecimal::of((string) $value)->toScale((int) $this->args[1], RoundingMode::HalfUp),
            default => (string) $value,
        };
    }

    /**
     * What is wrong with an imported value, or null when it is valid. User refs and record references are checked
     * against the document by the caller.
     */
    public function problem(mixed $value): ?string
    {
        if ($value === null) {
            return $this->nullable ? null : 'is required';
        }
        $max = (int) ($this->args[0] ?? 0);

        return match ($this->type) {
            'string' => ! is_string($value) ? 'must be a string' : (trim($value) === '' ? 'must not be empty' : self::longer($value, $max)),
            'text' => is_string($value) ? self::longer($value, $max) : 'must be a string',
            'int' => is_int($value) && $value >= (int) $this->args[0] && $value <= (int) $this->args[1] ? null : 'must be a whole number from '.$this->args[0].' to '.$this->args[1],
            'bool' => is_bool($value) ? null : 'must be true or false',
            'date' => is_string($value) && self::date($value) ? null : 'must be a date (YYYY-MM-DD)',
            'datetime' => is_string($value) && self::time($value) !== null ? null : 'must be a time (RFC 3339)',
            'decimal' => is_string($value) && preg_match('/^\d{1,'.$this->args[0].'}(\.\d{1,'.$this->args[1].'})?$/', $value) === 1 ? null : 'must be a decimal string',
            'in' => is_string($value) && in_array($value, $this->args, true) ? null : 'has an unknown value',
            'enum' => is_string($value) && $this->enum($value) !== null ? null : 'has an unknown value',
            'email' => ! is_string($value) ? 'must be a string' : (self::longer($value, $max) ?? ((new EmailValidator)->isValid($value, new RFCValidation) ? null : 'must be an email address')),
            'url' => ! is_string($value) ? 'must be a string' : (self::longer($value, $max) ?? (Str::isUrl($value, ['http', 'https']) ? null : 'must be an http or https address')),
            'user' => is_string($value) ? null : 'must be a user ref',
            'ref' => is_int($value) && $value > 0 ? null : 'must be the id of a record',
            default => 'has an unknown type',
        };
    }

    /** A valid imported value as it is stored. User columns are turned into user ids by the caller. */
    public function import(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($this->type) {
            'datetime' => self::time((string) $value)?->setTimezone(self::zone())->format('Y-m-d H:i:s'),
            'decimal' => (string) BigDecimal::of((string) $value)->toScale((int) $this->args[1]),
            default => $value,
        };
    }

    private function enum(string $value): ?BackedEnum
    {
        /** @var class-string<BackedEnum> $class */
        $class = $this->args[0];

        return $class::tryFrom($value);
    }

    private static function longer(string $value, int $max): ?string
    {
        return mb_strlen($value) > $max ? 'is longer than '.$max.' characters' : null;
    }

    private static function date(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** An RFC 3339 time with seconds and an offset (`Z` or `±hh:mm`), or null. */
    private static function time(string $value): ?CarbonImmutable
    {
        $pattern = '/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/';
        if (preg_match($pattern, $value, $m) !== 1 || ! self::date($m[1])) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    /** Stored times are in the application's time zone. */
    private static function zone(): string
    {
        return (string) config('app.timezone');
    }
}
