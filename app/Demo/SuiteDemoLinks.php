<?php

namespace App\Demo;

use App\Models\Plan;
use App\Models\PlanDocument;
use App\Oidc\Settings;
use stdClass;

/**
 * The links between the example records of the suite's apps. An app does not know the others' addresses, so the
 * dashboard carries them: records() gives the page of the example plan that another app refers to, and set() puts the
 * other app's page on the example document here. Only rows with the `demo` mark are ever read or changed, and the links
 * go with the example data.
 */
final class SuiteDemoLinks
{
    /** The most links in one request, and the longest address. */
    public const MAX_LINKS = 100;

    public const MAX_URL = 2000;

    /**
     * The links of a request, `{"links": {"<key>": "https://…"}}`, or null for a body that is not that.
     *
     * @return array<string, string>|null
     */
    public static function parse(string $body): ?array
    {
        $json = json_decode($body);
        if (! $json instanceof stdClass || ! ($json->links ?? null) instanceof stdClass) {
            return null;
        }
        $links = get_object_vars($json->links);
        foreach ($links as $url) {
            if (! self::isWebAddress($url)) {
                return null;
            }
        }

        /** @var array<string, string> $links */
        return count($links) <= self::MAX_LINKS ? $links : null;
    }

    private static function isWebAddress(mixed $url): bool
    {
        return is_string($url) && mb_strlen($url) <= self::MAX_URL && preg_match('/[\s<>"\\\\]/', $url) !== 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * The page of the example plan that Document Expiry Tracker refers to, if it still exists.
     *
     * @return array<string, string>
     */
    public static function records(): array
    {
        $plan = Plan::query()->where('demo', true)->where('employee_name', SuiteDemo::NEWCOMER)->orderBy('id')->first();

        return $plan === null ? [] : ['onboarding-antti' => Settings::baseUrl().route('plans.show', $plan, false)];
    }

    /**
     * Sets the links that are known here and leaves the rest out.
     *
     * @param  array<string, string>  $links
     */
    public static function set(array $links): void
    {
        if (isset($links['document-safety-card'])) {
            PlanDocument::query()->where('demo', true)->where('document_id', SuiteDemo::SAFETY_CARD_ID)->update(['url' => $links['document-safety-card']]);
        }
    }
}
