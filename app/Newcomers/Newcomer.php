<?php

namespace App\Newcomers;

use App\Booking\OfficeBooking;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** A new person of Staff Manager, as it told (GET /api/suite/newcomers): only what a plan needs. */
final readonly class Newcomer
{
    public function __construct(
        public string $app,
        public string $id,
        public string $name,
        public string $email,
        public string $jobTitle,
        public string $team,
        public CarbonImmutable $start,
        public ?string $supervisorName,
        public string $supervisorEmail,
        public ?string $url,
    ) {}

    /** An item of the answer, or null when its shape is wrong. */
    public static function parse(mixed $item, string $app): ?self
    {
        if (! is_array($item)) {
            return null;
        }
        $id = OfficeBooking::id($item['id'] ?? null);
        $name = self::text($item['name'] ?? null, 150);
        $start = self::date($item['start'] ?? null);
        if ($id === null || $name === '' || $start === null) {
            return null;
        }
        $supervisor = is_array($item['supervisor'] ?? null) ? $item['supervisor'] : [];
        $supervisorName = self::text($supervisor['name'] ?? null, 150);

        return new self(
            $app, $id, $name, self::text($item['email'] ?? null, 254), self::text($item['title'] ?? null, 150), self::text($item['team'] ?? null, 150), $start,
            $supervisorName === '' ? null : $supervisorName, self::text($supervisor['email'] ?? null, 254), OfficeBooking::webAddress($item['url'] ?? null),
        );
    }

    /**
     * Where the plan comes from, sealed for the person's form: the browser carries it back unchanged, so nobody can
     * take a person whom Staff Manager did not show to them.
     */
    public function seal(User $user): string
    {
        return Crypt::encryptString((string) json_encode(['user' => $user->id, 'app' => $this->app, 'id' => $this->id, 'url' => $this->url]));
    }

    /**
     * The sealed reference of a form as the columns of a plan, or null for one that is not from the person's own form.
     *
     * @return array{source_app: string, source_id: string, source_url: string|null}|null
     */
    public static function open(string $sealed, User $user): ?array
    {
        try {
            $value = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($value) || ($value['user'] ?? null) !== $user->id || ! is_string($value['app'] ?? null) || ! is_string($value['id'] ?? null)) {
            return null;
        }

        return ['source_app' => $value['app'], 'source_id' => $value['id'], 'source_url' => is_string($value['url'] ?? null) ? $value['url'] : null];
    }

    /** Text as plain text on one line, cut to its field. Anything else is empty. */
    private static function text(mixed $value, int $max): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)), 0, $max);
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }
}
