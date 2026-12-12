<?php

namespace App\Booking;

use Illuminate\Http\Client\Response;

/**
 * Why a call to Office Booking did not give what was asked, from the answer's status and error code (JSP-IT Business
 * Suite integration contract 1): 401 sign in again, 403 no access there, 404 or 405 without a `not_found` error the
 * installed version does not offer it, 409 a booking rule (with its `reason`), and anything else not reachable. The
 * texts are translated here; a message from Office Booking is plain text of one line, shown escaped.
 */
final readonly class Failure
{
    public const SIGN_IN = 'sign_in';

    public const FORBIDDEN = 'forbidden';

    public const NOT_FOUND = 'not_found';

    public const UNSUPPORTED = 'unsupported';

    public const UNREACHABLE = 'unreachable';

    public const INVALID = 'invalid';

    public const VALIDATION = 'validation';

    public const NOT_BOOKABLE = 'not_bookable';

    public const KEY_REUSED = 'key_reused';

    public const CANCELLED = 'cancelled';

    /** The reasons of 409 not_bookable and of the availability that have a text of their own. */
    public const REASONS = ['booked', 'unavailable', 'closed', 'outside_opening_hours', 'in_past', 'too_far_ahead', 'too_long', 'over_capacity', 'not_on_grid', 'nonexistent_time', 'ended', 'cancelled'];

    private function __construct(public string $kind, public ?string $reason = null, public ?string $remoteMessage = null) {}

    public static function of(string $kind): self
    {
        return new self($kind);
    }

    /** The failure that an answer other than the expected success means; null or an exception is not reachable. */
    public static function fromResponse(mixed $response): self
    {
        if (! $response instanceof Response) {
            return new self(self::UNREACHABLE);
        }
        $json = $response->json();
        $error = is_array($json) && is_string($json['error'] ?? null) ? $json['error'] : null;
        $message = is_array($json) ? self::plain($json['message'] ?? null) : null;

        return match (true) {
            $response->status() === 401 => new self(self::SIGN_IN),
            $response->status() === 403 => new self(self::FORBIDDEN),
            $response->status() === 404 && $error === 'not_found' => new self(self::NOT_FOUND),
            in_array($response->status(), [404, 405], true) => new self(self::UNSUPPORTED),
            $response->status() === 409 && $error === 'not_bookable' => new self(self::NOT_BOOKABLE, self::reasonOf($json), $message),
            $response->status() === 422 && $error === 'idempotency_key_reused' => new self(self::KEY_REUSED),
            $response->status() === 400 => new self(self::VALIDATION, null, $message),
            default => new self(self::UNREACHABLE),
        };
    }

    /** What the person is told, in the current language. */
    public function message(): string
    {
        if ($this->kind === self::NOT_BOOKABLE) {
            if ($this->reason !== null && in_array($this->reason, self::REASONS, true)) {
                return __('workspace.reasons.'.$this->reason);
            }

            return $this->remoteMessage ?? __('workspace.errors.not_bookable');
        }
        if ($this->kind === self::VALIDATION && $this->remoteMessage !== null) {
            return __('workspace.errors.validation_message', ['message' => $this->remoteMessage]);
        }

        return __('workspace.errors.'.$this->kind);
    }

    public function needsSignIn(): bool
    {
        return $this->kind === self::SIGN_IN;
    }

    /** A known reason code, or null. */
    private static function reasonOf(mixed $json): ?string
    {
        $reason = is_array($json) ? ($json['reason'] ?? null) : null;

        return is_string($reason) && preg_match('/^[a-z_]{1,40}$/', $reason) === 1 ? $reason : null;
    }

    /** Text from Office Booking as plain text on one line, at most 200 characters, or null. */
    public static function plain(mixed $text, int $max = 200): ?string
    {
        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
