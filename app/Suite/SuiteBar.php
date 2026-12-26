<?php

namespace App\Suite;

use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The suite bar of JSP-IT Business Suite (integration contract 1, "Suite bar"): the bell with the person's number of
 * unread notifications and the administrators' messages. The page's script asks GET /suite-bar of this application,
 * which asks the dashboard (GET <SUITE_INTERNAL_URL or SUITE_URL>/api/suite-bar) from the server with the person's own
 * access token; the browser never gets the token.
 *
 * Each call waits 3 seconds at most and does not follow redirects. The answer, or the lack of one, is kept in the
 * person's session for 60 seconds, so that a busy page does not ask the dashboard on every load; a dismissal clears it.
 * The dashboard's answer is not trusted: it is checked and cleaned, and anything that does not fit is left out.
 */
final class SuiteBar
{
    public const PATH = '/api/suite-bar';

    /** Seconds to wait for the dashboard. */
    public const TIMEOUT = 3;

    /** Seconds that an answer is kept in the session. */
    public const CACHE_SECONDS = 60;

    public const MAX_MESSAGES = 10;

    public const SESSION_KEY = 'suite_bar';

    public function __construct(private readonly SessionTokens $tokens) {}

    /** The page shows the bar's place: the bar is on and the session holds the person's tokens. */
    public static function shown(Request $request): bool
    {
        return Settings::suiteBarEnabled() && SessionTokens::has($request);
    }

    /**
     * The checked bar for the signed-in person, or null when there is none: the bar is off, the person has no token
     * (a password sign-in, an old session or a failed refresh), or the dashboard refused, failed, was too slow or
     * answered something that is not a suite bar.
     *
     * @return array{unread: int, unreadText: string, complete: bool, panelUrl: string, messages: list<array{id: int, severity: string, text: string, link: string|null}>, language?: string}|null
     */
    public function current(Request $request, string $locale): ?array
    {
        if (! Settings::suiteBarEnabled() || $request->user() === null) {
            return null;
        }
        $session = $request->session();
        $cached = $session->get(self::SESSION_KEY);
        if (is_array($cached) && ($cached['locale'] ?? null) === $locale && is_int($cached['at'] ?? null)
            && $cached['at'] > now()->getTimestamp() - self::CACHE_SECONDS && array_key_exists('bar', $cached)) {
            /** @var array{unread: int, unreadText: string, complete: bool, panelUrl: string, messages: list<array{id: int, severity: string, text: string, link: string|null}>, language?: string}|null */
            return $cached['bar'];
        }

        $bar = $this->ask($request, $locale);
        $session->put(self::SESSION_KEY, ['at' => now()->getTimestamp(), 'locale' => $locale, 'bar' => $bar]);

        return $bar;
    }

    /** Sends the dismissal of a message to the dashboard. Failures are only logged: the banner goes away anyway. */
    public function dismiss(Request $request, int $id, string $locale): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
        if (! Settings::suiteBarEnabled() || $request->user() === null) {
            return;
        }
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return;
        }
        try {
            $response = Http::withToken($token)->acceptJson()->withHeaders(['Accept-Language' => $locale])
                ->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting()
                ->post(Settings::suiteInternalUrl().self::PATH.'/messages/'.$id.'/dismiss');
        } catch (Throwable $e) {
            Log::info('The suite dashboard is not reachable for a dismissal.', ['error' => $e::class]);

            return;
        }
        if (! in_array($response->status(), [200, 204, 404], true)) {
            Log::info('The suite dashboard did not take a dismissal.', ['status' => $response->status()]);
        }
    }

    /** @return array{unread: int, unreadText: string, complete: bool, panelUrl: string, messages: list<array{id: int, severity: string, text: string, link: string|null}>, language?: string}|null */
    private function ask(Request $request, string $locale): ?array
    {
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return null;
        }
        try {
            $response = Http::withToken($token)->acceptJson()->withHeaders(['Accept-Language' => $locale])
                ->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting()
                ->get(Settings::suiteInternalUrl().self::PATH);
        } catch (Throwable $e) {
            Log::info('The suite dashboard is not reachable for the suite bar.', ['error' => $e::class]);

            return null;
        }
        if ($response->status() !== 200) {
            if ($response->status() >= 500) {
                Log::info('The suite dashboard answered the suite bar.', ['status' => $response->status()]);
            }

            return null;
        }

        return self::parse($response->json());
    }

    /**
     * A dashboard answer (contract 1) cleaned for the page, or null when the answer as a whole is not one. Messages
     * that do not fit are left out, an unknown severity is `info`, and a link that is not an http or https address is
     * dropped. The panel's address is used only under SUITE_URL; otherwise the bell leads to <SUITE_URL>/notifications.
     *
     * @return array{unread: int, unreadText: string, complete: bool, panelUrl: string, messages: list<array{id: int, severity: string, text: string, link: string|null}>, language?: string}|null
     */
    public static function parse(mixed $json): ?array
    {
        if (! is_array($json) || ($json['contract'] ?? null) !== 1 || ! is_int($json['unread'] ?? null) || $json['unread'] < 0) {
            return null;
        }
        $unread = $json['unread'];
        $unreadText = $json['unreadText'] ?? null;
        if (! is_string($unreadText) || ! mb_check_encoding($unreadText, 'UTF-8') || trim($unreadText) === '' || mb_strlen($unreadText) > 40) {
            $unreadText = trans_choice('app.suite_bar.unread', $unread, ['count' => $unread]);
        }

        $messages = [];
        $list = $json['messages'] ?? [];
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $message) {
            $clean = self::message($message);
            if ($clean !== null) {
                $messages[] = $clean;
            }
            if (count($messages) === self::MAX_MESSAGES) {
                break;
            }
        }

        // The language the person has chosen in the suite; missing when there is none or the dashboard is older.
        $language = SuiteLanguage::checked($json['language'] ?? null);

        return [
            'unread' => $unread,
            'unreadText' => self::oneLine($unreadText),
            'complete' => ($json['complete'] ?? true) !== false,
            'panelUrl' => self::panelUrl($json['panelUrl'] ?? null),
            'messages' => $messages,
        ] + ($language === null ? [] : ['language' => $language]);
    }

    /** The bell's address: the dashboard's panel if it is under SUITE_URL, otherwise <SUITE_URL>/notifications. */
    public static function panelUrl(mixed $url): string
    {
        $suite = Settings::suiteUrl();
        $link = self::webAddress($url);
        if ($link !== null && $link !== $suite && str_starts_with($link, $suite)
            && in_array($link[strlen($suite)], ['/', '?', '#'], true)) {
            return $link;
        }

        return $suite.'/notifications';
    }

    /** An absolute http or https address of at most 500 characters, or null. */
    public static function webAddress(mixed $url): ?string
    {
        if (! is_string($url) || mb_strlen($url) > 500 || preg_match('/[\s<>"\\\\]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
    }

    /** @return array{id: int, severity: string, text: string, link: string|null}|null */
    private static function message(mixed $message): ?array
    {
        if (! is_array($message)) {
            return null;
        }
        $id = $message['id'] ?? null;
        $text = $message['text'] ?? null;
        if (! is_int($id) || $id < 1 || ! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 500) {
            return null;
        }
        $text = self::oneLine($text);
        if ($text === '') {
            return null;
        }

        return [
            'id' => $id,
            'severity' => ($message['severity'] ?? null) === 'warning' ? 'warning' : 'info',
            'text' => $text,
            'link' => self::webAddress($message['link'] ?? null),
        ];
    }

    /** Plain text on one line: control characters and runs of white space become one space. */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
    }
}
