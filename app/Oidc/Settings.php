<?php

namespace App\Oidc;

/** The single sign-on settings (config/oidc.php) and the addresses built from APP_URL. */
final class Settings
{
    /** Single sign-on is on when an issuer is configured. */
    public static function enabled(): bool
    {
        return self::issuer() !== '';
    }

    public static function issuer(): string
    {
        return (string) config('oidc.issuer');
    }

    public static function clientId(): string
    {
        return (string) config('oidc.client_id');
    }

    public static function clientSecret(): string
    {
        return (string) config('oidc.client_secret');
    }

    /** Name on the sign-in button, or null for the generic text. */
    public static function providerName(): ?string
    {
        $name = (string) config('oidc.provider_name');

        return $name === '' ? null : $name;
    }

    /** Password sign-in is available. It is always available without single sign-on. */
    public static function localLogin(): bool
    {
        return ! self::enabled() || (bool) config('oidc.local_login');
    }

    /** Address of the JSP-IT Business Suite dashboard, or an empty string. */
    public static function suiteUrl(): string
    {
        return (string) config('oidc.suite_url');
    }

    /** Internal address of Office Booking (SUITE_BOOKING_URL) without a trailing slash, or an empty string. */
    public static function bookingUrl(): string
    {
        return (string) config('oidc.booking_url');
    }

    /** Booking from Office Booking is on: single sign-on (for the person's own token) and Office Booking's address. */
    public static function bookingEnabled(): bool
    {
        return self::enabled() && self::bookingUrl() !== '';
    }

    /** The application's public base URL (APP_URL) without a trailing slash. */
    public static function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function redirectUri(): string
    {
        return self::baseUrl().'/auth/oidc/callback';
    }

    public static function postLogoutRedirectUri(): string
    {
        return self::baseUrl().'/';
    }

    /** Scheme and host of the issuer, for the Content Security Policy. */
    public static function issuerOrigin(): string
    {
        $parts = parse_url(self::issuer());
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Configuration errors that keep the application from starting.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $issuer = self::issuer();
        if ($issuer === '') {
            if (! (bool) config('oidc.local_login')) {
                $problems[] = 'AUTH_LOCAL_LOGIN=false needs single sign-on: set OIDC_ISSUER.';
            }
        } else {
            if (! self::isHttpUrl($issuer)) {
                $problems[] = 'OIDC_ISSUER must start with https:// or http://.';
            }
            if (self::clientId() === '') {
                $problems[] = 'OIDC_CLIENT_ID must not be empty.';
            }
            if (is_string(config('oidc.client_secret_file_missing'))) {
                $problems[] = 'OIDC_CLIENT_SECRET_FILE cannot be read: '.config('oidc.client_secret_file_missing').'.';
            } elseif (self::clientSecret() === '') {
                $problems[] = 'OIDC_CLIENT_SECRET (or OIDC_CLIENT_SECRET_FILE) is required with OIDC_ISSUER.';
            }
            if (! self::isHttpUrl(self::baseUrl())) {
                $problems[] = 'APP_URL must be the public https:// or http:// address: the sign-in redirect address is built from it.';
            }
        }
        if (self::suiteUrl() !== '' && ! self::isHttpUrl(self::suiteUrl())) {
            $problems[] = 'SUITE_URL must start with https:// or http://.';
        }
        if (self::bookingUrl() !== '' && ! self::isHttpUrl(self::bookingUrl())) {
            $problems[] = 'SUITE_BOOKING_URL must start with https:// or http://.';
        }

        return $problems;
    }

    private static function isHttpUrl(string $url): bool
    {
        return (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
}
