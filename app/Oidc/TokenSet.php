<?php

namespace App\Oidc;

/**
 * The person's access token, the refresh token and when the access token expires (a Unix time), as the provider's
 * token endpoint gave them. Kept only in the server-side session (see SessionTokens), never in the browser or logs.
 */
final readonly class TokenSet
{
    public function __construct(public string $access, public ?string $refresh, public int $expires) {}

    /**
     * The tokens of a token endpoint answer, or null when it has no access token. Without `expires_in` the access token
     * is taken to last a minute; a missing refresh token keeps $refresh.
     */
    public static function fromResponse(mixed $json, int $now, ?string $refresh = null): ?self
    {
        if (! is_array($json)) {
            return null;
        }
        $access = $json['access_token'] ?? null;
        if (! is_string($access) || $access === '' || strlen($access) > 16384) {
            return null;
        }
        $newRefresh = $json['refresh_token'] ?? null;
        $lifetime = $json['expires_in'] ?? null;
        $lifetime = is_int($lifetime) || (is_string($lifetime) && ctype_digit($lifetime)) ? (int) $lifetime : 60;

        return new self(
            $access,
            is_string($newRefresh) && $newRefresh !== '' && strlen($newRefresh) <= 16384 ? $newRefresh : $refresh,
            $now + max(0, min($lifetime, 86400)),
        );
    }

    /** @return array{access: string, refresh: string|null, expires: int} */
    public function toArray(): array
    {
        return ['access' => $this->access, 'refresh' => $this->refresh, 'expires' => $this->expires];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_string($value['access'] ?? null) || ! is_int($value['expires'] ?? null)) {
            return null;
        }
        $refresh = $value['refresh'] ?? null;

        return new self($value['access'], is_string($refresh) ? $refresh : null, $value['expires']);
    }
}
