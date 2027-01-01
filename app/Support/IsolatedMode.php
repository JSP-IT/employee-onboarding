<?php

namespace App\Support;

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;

/**
 * Isolated mode (ISOLATED_MODE=true, config/isolated.php): the application opens no outbound connection of any kind and
 * works with its own accounts. It wins over every setting that would connect out: App\Oidc\Settings reads them as
 * empty, and App\Providers\IsolatedModeServiceProvider refuses whatever is tried anyway. The application's own database
 * is not an outbound connection.
 */
final class IsolatedMode
{
    /** The settings that would open a connection, by the configuration key that holds them. */
    private const SETTINGS = [
        'OIDC_ISSUER' => 'oidc.issuer',
        'OIDC_CLIENT_SECRET' => 'oidc.client_secret',
        'OIDC_PROVIDER_NAME' => 'oidc.provider_name',
        'SUITE_URL' => 'oidc.suite_url',
        'SUITE_INTERNAL_URL' => 'oidc.suite_internal_url',
        'SUITE_BOOKING_URL' => 'oidc.booking_url',
        'SUITE_DOCUMENTS_URL' => 'oidc.documents_url',
        'SUITE_NEWCOMERS_URL' => 'oidc.newcomers_url',
        'LOG_SLACK_WEBHOOK_URL' => 'logging.channels.slack.url',
        'PAPERTRAIL_URL' => 'logging.channels.papertrail.handler_with.host',
    ];

    private const MAIL_SETTINGS = [
        'MAIL_URL' => 'mail.mailers.smtp.url',
        'MAIL_HOST' => 'mail.mailers.smtp.host',
        'MAIL_USERNAME' => 'mail.mailers.smtp.username',
        'MAIL_PASSWORD' => 'mail.mailers.smtp.password',
    ];

    /** Log drivers that write on this computer. */
    private const LOCAL_LOG_DRIVERS = ['stack', 'single', 'daily', 'monthly', 'syslog', 'errorlog'];

    /** The value of the setting, or null for one that is not a yes or a no. */
    public static function parse(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (is_scalar($value) || $value === null ? strtolower(trim((string) $value)) : 'invalid') {
            'true', 'yes', '1' => true,
            'false', 'no', '0', '' => false,
            default => null,
        };
    }

    /** An invalid value counts as on: it stops the start, and nothing may connect out before that. */
    public static function on(): bool
    {
        return self::parse(config('isolated.mode')) !== false;
    }

    /**
     * The names of the settings that are given but ignored, for the log and the settings page.
     *
     * @return list<string>
     */
    public static function ignored(): array
    {
        return self::on() ? array_values((array) config('isolated.ignored')) : [];
    }

    /** @return list<string> */
    public static function findIgnored(): array
    {
        $settings = self::SETTINGS;
        $names = [];
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            $names[] = 'MAIL_MAILER';
            $settings += config('mail.default') === 'smtp' ? self::MAIL_SETTINGS : [];
        }
        if (! (bool) config('oidc.local_login')) {
            $names[] = 'AUTH_LOCAL_LOGIN';
        }
        foreach ($settings as $name => $key) {
            if (trim((string) config($key)) !== '') {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * The log channels with every channel that would send the log to another server (Slack, Papertrail or one added
     * later) writing to the standard error output instead, so that nothing is lost.
     *
     * @param  array<string, array<string, mixed>>  $channels
     * @return array<string, array<string, mixed>>
     */
    public static function localLogChannels(array $channels): array
    {
        return array_map(function (array $channel): array {
            $driver = $channel['driver'] ?? null;
            $local = $driver === null || in_array($driver, self::LOCAL_LOG_DRIVERS, true)
                || ($driver === 'monolog' && in_array($channel['handler'] ?? null, [StreamHandler::class, NullHandler::class], true));

            return $local ? $channel : [
                'driver' => 'monolog',
                'level' => $channel['level'] ?? 'debug',
                'handler' => StreamHandler::class,
                'handler_with' => ['stream' => 'php://stderr'],
            ];
        }, $channels);
    }
}
