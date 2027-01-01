<?php

namespace App\Oidc;

use App\Support\IsolatedMode;

/**
 * The single sign-on and suite settings (config/oidc.php) and the addresses built from APP_URL. In isolated mode every
 * setting that would connect out reads as empty, so all that depends on them is off.
 */
final class Settings
{
    /** Single sign-on is on when an issuer is configured. */
    public static function enabled(): bool
    {
        return self::issuer() !== '';
    }

    public static function issuer(): string
    {
        return self::outbound('oidc.issuer');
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

        // The suite's own settings have had the product's name, but the suite is called Business Suite in the texts.
        return $name === '' ? null : ($name === 'JSP-IT Business Suite' ? 'Business Suite' : $name);
    }

    /** Password sign-in is available. It is always available without single sign-on. */
    public static function localLogin(): bool
    {
        return ! self::enabled() || (bool) config('oidc.local_login');
    }

    /** Address of the JSP-IT Business Suite dashboard, or an empty string. */
    public static function suiteUrl(): string
    {
        return self::outbound('oidc.suite_url');
    }

    /** Address of the suite dashboard for calls from this server: SUITE_INTERNAL_URL, or SUITE_URL. */
    public static function suiteInternalUrl(): string
    {
        $internal = self::outbound('oidc.suite_internal_url');

        return $internal !== '' ? $internal : self::suiteUrl();
    }

    /** The suite bar (the bell and the administrators' messages) is there: SUITE_URL is set and single sign-on is on. */
    public static function suiteBarEnabled(): bool
    {
        return self::enabled() && self::suiteUrl() !== '';
    }

    /** Internal address of Office Booking (SUITE_BOOKING_URL) without a trailing slash, or an empty string. */
    public static function bookingUrl(): string
    {
        return self::outbound('oidc.booking_url');
    }

    /** Booking from Office Booking is on: single sign-on (for the person's own token) and Office Booking's address. */
    public static function bookingEnabled(): bool
    {
        return self::enabled() && self::bookingUrl() !== '';
    }

    /** Internal address of Document Expiry Tracker (SUITE_DOCUMENTS_URL) without a trailing slash, or an empty string. */
    public static function documentsUrl(): string
    {
        return self::outbound('oidc.documents_url');
    }

    /** Adding documents to Document Expiry Tracker is on: single sign-on (for the person's own token) and its address. */
    public static function documentsEnabled(): bool
    {
        return self::enabled() && self::documentsUrl() !== '';
    }

    /** Internal address of Staff Manager (SUITE_NEWCOMERS_URL) without a trailing slash, or an empty string. */
    public static function newcomersUrl(): string
    {
        return self::outbound('oidc.newcomers_url');
    }

    /** The new people of Staff Manager are offered: single sign-on (for the person's own token) and its address. */
    public static function newcomersEnabled(): bool
    {
        return self::enabled() && self::newcomersUrl() !== '';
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
        if (IsolatedMode::parse(config('isolated.mode')) === null) {
            return ['ISOLATED_MODE must be true or false.'];
        }
        $problems = [];
        $issuer = self::issuer();
        if ($issuer === '') {
            if (! IsolatedMode::on() && ! (bool) config('oidc.local_login')) {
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
        $internal = self::outbound('oidc.suite_internal_url');
        if ($internal !== '' && ! self::isHttpUrl($internal)) {
            $problems[] = 'SUITE_INTERNAL_URL must start with https:// or http://.';
        }
        if (self::bookingUrl() !== '' && ! self::isHttpUrl(self::bookingUrl())) {
            $problems[] = 'SUITE_BOOKING_URL must start with https:// or http://.';
        }
        if (str_contains(self::documentsUrl(), ',')) {
            $problems[] = 'SUITE_DOCUMENTS_URL takes the address of one app.';
        } elseif (self::documentsUrl() !== '' && ! self::isHttpUrl(self::documentsUrl())) {
            $problems[] = 'SUITE_DOCUMENTS_URL must start with https:// or http://.';
        }
        if (str_contains(self::newcomersUrl(), ',')) {
            $problems[] = 'SUITE_NEWCOMERS_URL takes the address of one app.';
        } elseif (self::newcomersUrl() !== '' && ! self::isHttpUrl(self::newcomersUrl())) {
            $problems[] = 'SUITE_NEWCOMERS_URL must start with https:// or http://.';
        }

        return $problems;
    }

    /** A setting that leads to an outbound connection: empty in isolated mode. */
    private static function outbound(string $key): string
    {
        return IsolatedMode::on() ? '' : (string) config($key);
    }

    private static function isHttpUrl(string $url): bool
    {
        return (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
}
