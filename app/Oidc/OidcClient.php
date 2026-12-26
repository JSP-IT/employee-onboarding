<?php

namespace App\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Talks to the OpenID Connect provider: discovery, the authorization code flow with PKCE, and the validation of ID
 * tokens and access tokens with the provider's signing keys. The discovery document and the keys are cached for a
 * few minutes; a failed discovery is not cached, so the application can start before the provider is ready.
 */
final class OidcClient
{
    /** Seconds to wait for the provider. */
    private const TIMEOUT = 10;

    /** Seconds of clock difference allowed when checking the token times. */
    private const LEEWAY = 60;

    /** The address the browser goes to for signing in, with the language for the provider's pages if it is known. */
    public function authorizationUrl(string $state, string $nonce, string $verifier, ?string $language = null): string
    {
        return self::withQuery($this->endpoint('authorization_endpoint'), [
            'response_type' => 'code',
            'client_id' => Settings::clientId(),
            'redirect_uri' => Settings::redirectUri(),
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($verifier),
            'code_challenge_method' => 'S256',
        ] + ($language === null ? [] : ['ui_locales' => $language]));
    }

    /** PKCE S256 code challenge of a verifier. */
    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * Exchanges the callback's authorization code for tokens and validates the ID token.
     *
     * @return array{0: Claims, 1: string, 2: TokenSet|null} The claims, the raw ID token (kept for signing out) and
     *                                                       the access and refresh tokens, if the provider gave them.
     *
     * @throws ProviderUnavailable
     * @throws InvalidToken
     */
    public function exchangeCode(string $code, string $verifier, string $nonce): array
    {
        $response = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => Settings::redirectUri(),
            'code_verifier' => $verifier,
        ]);
        $idToken = $response->json('id_token');
        if (! $response->successful() || ! is_string($idToken) || $idToken === '') {
            $error = $response->json('error');
            throw new InvalidToken('The provider gave no ID token: '.(is_string($error) ? $error : 'status '.$response->status()));
        }

        return [$this->verifyIdToken($idToken, $nonce), $idToken, TokenSet::fromResponse($response->json(), now()->getTimestamp())];
    }

    /**
     * New tokens for a refresh token (grant_type=refresh_token). A provider that keeps the refresh token may leave it
     * out of the answer; then the old one stays.
     *
     * @throws ProviderUnavailable
     * @throws InvalidToken When the provider refuses the refresh token, for example after its session ended.
     */
    public function refresh(string $refreshToken): TokenSet
    {
        $response = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        $tokens = $response->successful() ? TokenSet::fromResponse($response->json(), now()->getTimestamp(), $refreshToken) : null;
        if ($tokens === null) {
            $error = $response->json('error');
            throw new InvalidToken('The provider refused the refresh token: '.(is_string($error) ? $error : 'status '.$response->status()));
        }

        return $tokens;
    }

    /**
     * A request to the token endpoint with the client's credentials, as the provider takes them.
     *
     * @param  array<string, string>  $form
     *
     * @throws ProviderUnavailable
     */
    private function tokenRequest(array $form): Response
    {
        $discovery = $this->discovery();
        $request = $this->http()->asForm();
        $methods = $discovery['token_endpoint_auth_methods_supported'] ?? null;
        if (is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true)) {
            $form += ['client_id' => Settings::clientId(), 'client_secret' => Settings::clientSecret()];
        } else {
            $request->withBasicAuth(rawurlencode(Settings::clientId()), rawurlencode(Settings::clientSecret()));
        }

        try {
            $response = $request->post((string) $discovery['token_endpoint'], $form);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('The token endpoint is not reachable.', previous: $e);
        }
        if ($response->serverError()) {
            throw new ProviderUnavailable("The token endpoint answered with status {$response->status()}.");
        }

        return $response;
    }

    /**
     * Validates an ID token: signature, issuer, audience, expiry and nonce.
     *
     * @throws ProviderUnavailable
     * @throws InvalidToken
     */
    public function verifyIdToken(string $jwt, string $nonce): Claims
    {
        $payload = $this->decode($jwt);
        $tokenNonce = $payload['nonce'] ?? null;
        if ($nonce === '' || ! is_string($tokenNonce) || ! hash_equals($nonce, $tokenNonce)) {
            throw new InvalidToken('The nonce of the ID token does not match.');
        }
        $azp = $payload['azp'] ?? null;
        if (is_string($azp) && $azp !== Settings::clientId()) {
            throw new InvalidToken('The ID token was issued to another client.');
        }

        return Claims::fromPayload($payload, Settings::clientId());
    }

    /**
     * Validates a bearer access token for the summary endpoint: signature, issuer, expiry and that the audience
     * includes this application's client.
     *
     * @throws ProviderUnavailable
     * @throws InvalidToken
     */
    public function verifyAccessToken(string $jwt): Claims
    {
        return Claims::fromPayload($this->decode($jwt), Settings::clientId());
    }

    /**
     * Validates a logout token of OpenID Connect Back-Channel Logout: signature, issuer, audience and times like an ID
     * token, and what tells it apart from the other tokens: the logout event, and no nonce.
     *
     * @return array{0: string|null, 1: string|null} The provider's session (sid) and the person (sub), at least one.
     *
     * @throws ProviderUnavailable
     * @throws InvalidToken
     */
    public function verifyLogoutToken(string $jwt): array
    {
        $payload = $this->decode($jwt);
        $events = $payload['events'] ?? null;
        if (! is_array($events) || ! is_array($events['http://schemas.openid.net/event/backchannel-logout'] ?? null)) {
            throw new InvalidToken('The token has no logout event.');
        }
        if (array_key_exists('nonce', $payload)) {
            throw new InvalidToken('A logout token must not have a nonce.');
        }
        if (! is_int($payload['iat'] ?? null) && ! is_float($payload['iat'] ?? null)) {
            throw new InvalidToken('The token has no issue time.');
        }
        $sid = $payload['sid'] ?? null;
        $subject = $payload['sub'] ?? null;
        foreach ([$sid, $subject] as $value) {
            if ($value !== null && (! is_string($value) || $value === '')) {
                throw new InvalidToken('The session or the subject of the token is not valid.');
            }
        }
        if ($sid === null && $subject === null) {
            throw new InvalidToken('The token has neither a session nor a subject.');
        }

        return [$sid, $subject];
    }

    /** Where the browser goes to end the provider's session, or null if the provider has no such address. */
    public function logoutUrl(string $idToken): ?string
    {
        try {
            $endpoint = $this->discovery()['end_session_endpoint'] ?? null;
        } catch (ProviderUnavailable) {
            return null;
        }
        if (! is_string($endpoint) || $endpoint === '') {
            return null;
        }

        return self::withQuery($endpoint, [
            'client_id' => Settings::clientId(),
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => Settings::postLogoutRedirectUri(),
        ]);
    }

    /**
     * Checks the signature and the standard claims of a token and returns its claims.
     *
     * @return array<string, mixed>
     */
    private function decode(string $jwt): array
    {
        $keys = $this->keys();
        $kid = self::keyId($jwt);
        if ($kid !== null && ! isset($keys[$kid]) && Cache::add($this->cacheKey('jwks-refreshed'), true, 60)) {
            // The provider may have rotated its keys. Fetched again at most once a minute.
            $keys = $this->keys(refresh: true);
        }

        JWT::$leeway = self::LEEWAY;
        JWT::$timestamp = now()->getTimestamp();
        try {
            $payload = json_decode((string) json_encode(JWT::decode($jwt, $keys)), true);
        } catch (Throwable $e) {
            throw new InvalidToken('The token was rejected: '.$e->getMessage(), previous: $e);
        } finally {
            JWT::$timestamp = null;
        }
        if (! is_array($payload)) {
            throw new InvalidToken('The token has no claims.');
        }

        $issuer = $payload['iss'] ?? null;
        if (! is_string($issuer) || rtrim($issuer, '/') !== Settings::issuer()) {
            throw new InvalidToken('The token is from another issuer.');
        }
        $audience = $payload['aud'] ?? [];
        if (! in_array(Settings::clientId(), is_array($audience) ? $audience : [$audience], true)) {
            throw new InvalidToken('The token is not meant for this application.');
        }
        if (! is_int($payload['exp'] ?? null) && ! is_float($payload['exp'] ?? null)) {
            throw new InvalidToken('The token has no expiry time.');
        }

        return $payload;
    }

    /** The key id in the token's header, or null. */
    private static function keyId(string $jwt): ?string
    {
        try {
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }

    /**
     * The provider's signing keys by key id. Encryption keys and symmetric keys are left out.
     *
     * @return array<string, Key>
     */
    private function keys(bool $refresh = false): array
    {
        if ($refresh) {
            Cache::forget($this->cacheKey('jwks'));
        }
        /** @var array<string, mixed> $jwks */
        $jwks = Cache::remember($this->cacheKey('jwks'), $this->cacheSeconds(), function (): array {
            $jwks = $this->get((string) $this->discovery()['jwks_uri']);
            if (! is_array($jwks['keys'] ?? null)) {
                throw new ProviderUnavailable('The key set of the provider has no keys.');
            }

            return $jwks;
        });

        $keys = [];
        foreach ((array) $jwks['keys'] as $index => $jwk) {
            if (! is_array($jwk) || ($jwk['use'] ?? 'sig') !== 'sig') {
                continue;
            }
            $default = match ($jwk['kty'] ?? null) {
                'RSA' => 'RS256',
                'EC' => ['P-256' => 'ES256', 'P-384' => 'ES384', 'secp256k1' => 'ES256K'][$jwk['crv'] ?? ''] ?? null,
                'OKP' => 'EdDSA',
                default => null,
            };
            if ($default === null || str_starts_with((string) ($jwk['alg'] ?? ''), 'HS')) {
                continue;
            }
            try {
                $key = JWK::parseKey($jwk, $default);
            } catch (Throwable) {
                continue;
            }
            if ($key !== null) {
                $keys[is_string($jwk['kid'] ?? null) ? $jwk['kid'] : (string) $index] = $key;
            }
        }

        return $keys;
    }

    private function endpoint(string $name): string
    {
        return (string) $this->discovery()[$name];
    }

    /**
     * The provider's discovery document (OIDC_ISSUER/.well-known/openid-configuration).
     *
     * @return array<string, mixed>
     */
    private function discovery(): array
    {
        /** @var array<string, mixed> */
        return Cache::remember($this->cacheKey('discovery'), $this->cacheSeconds(), function (): array {
            $document = $this->get(Settings::issuer().'/.well-known/openid-configuration');
            if (! is_string($document['issuer'] ?? null) || rtrim($document['issuer'], '/') !== Settings::issuer()) {
                throw new ProviderUnavailable('The discovery document names another issuer.');
            }
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $field) {
                if (! is_string($document[$field] ?? null) || $document[$field] === '') {
                    throw new ProviderUnavailable("The discovery document has no {$field}.");
                }
            }

            return $document;
        });
    }

    /** @return array<string, mixed> */
    private function get(string $url): array
    {
        try {
            $response = $this->http()->get($url);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("{$url} is not reachable.", previous: $e);
        }
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new ProviderUnavailable("{$url} answered with status {$response->status()}.");
        }

        return $json;
    }

    private function http(): PendingRequest
    {
        $request = Http::acceptJson()->timeout(self::TIMEOUT)->connectTimeout(5);
        $resolve = self::localhostResolve(Settings::issuer(), gethostbyname(...));

        return $resolve === null ? $request : $request->withOptions(['curl' => [CURLOPT_RESOLVE => [$resolve]]]);
    }

    /**
     * curl answers every *.localhost name with the loopback address itself (RFC 6761) and never asks the system
     * resolver. Inside a container network, such as the one of JSP-IT Business Suite on a local computer, the provider's
     * *.localhost name leads to a reverse proxy instead: this returns the system resolver's address for curl
     * ("host:port:address"), or null when the issuer is not a *.localhost name or the system resolver has no other
     * answer.
     *
     * @param  callable(string): string  $resolve  gethostbyname()
     */
    public static function localhostResolve(string $issuer, callable $resolve): ?string
    {
        $parts = parse_url($issuer);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! str_ends_with($host, '.localhost')) {
            return null;
        }
        $address = $resolve($host);
        if ($address === $host || str_starts_with($address, '127.') || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $port = $parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80);

        return "{$host}:{$port}:{$address}";
    }

    private function cacheKey(string $name): string
    {
        return 'oidc.'.$name.'.'.sha1(Settings::issuer());
    }

    private function cacheSeconds(): int
    {
        return max(1, (int) config('oidc.cache_seconds', 300));
    }

    /** @param array<string, string> $query */
    private static function withQuery(string $url, array $query): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
