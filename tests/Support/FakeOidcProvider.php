<?php

namespace Tests\Support;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A fake OpenID Connect provider for the tests: discovery document, key set and token endpoint answered by
 * Http::fake(), and tokens signed with an RSA key made by OpenSSL. Nothing goes to the network.
 */
final class FakeOidcProvider
{
    public const ISSUER = 'https://auth.example.test/realms/suite';

    public const BASE_URL = 'https://onboarding.example.test';

    public const SUITE_URL = 'https://suite.example.test';

    /** @var array{pem: string, jwk: array<string, string>}|null */
    private static ?array $key = null;

    /** @var array{pem: string, jwk: array<string, string>}|null */
    private static ?array $otherKey = null;

    /** The ID token that the token endpoint gives for the next code. */
    public ?string $nextIdToken = null;

    /** @var list<Request> */
    public array $tokenRequests = [];

    /** @var list<string> */
    public array $requestedUrls = [];

    /** The refresh token that the token endpoint takes now. */
    public ?string $refreshToken = null;

    /** How many times the access token was refreshed. */
    public int $refreshes = 0;

    /** The token endpoint refuses every refresh token, as after the provider's session ended. */
    public bool $refuseRefresh = false;

    /** Answers the other requests, such as those to the suite dashboard; null (or a null answer) leaves them to other fakes. */
    public ?\Closure $others = null;

    private function __construct(public readonly string $clientId) {}

    /** Turns single sign-on on with this provider. */
    public static function install(string $clientId, bool $localLogin = true): self
    {
        config([
            'app.url' => self::BASE_URL,
            'oidc.issuer' => self::ISSUER,
            'oidc.client_id' => $clientId,
            'oidc.client_secret' => 'test-secret',
            'oidc.provider_name' => 'JSP-IT Business Suite',
            'oidc.local_login' => $localLogin,
            'oidc.suite_url' => self::SUITE_URL,
        ]);

        $provider = new self($clientId);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($provider) {
            $provider->requestedUrls[] = $request->url();

            return match ($request->url()) {
                self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => self::ISSUER.'/protocol/openid-connect/auth',
                    'token_endpoint' => self::ISSUER.'/protocol/openid-connect/token',
                    'jwks_uri' => self::ISSUER.'/protocol/openid-connect/certs',
                    'end_session_endpoint' => self::ISSUER.'/protocol/openid-connect/logout',
                    'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
                ]),
                // Like Keycloak, the key set also has an encryption key, which must not be used for signatures.
                self::ISSUER.'/protocol/openid-connect/certs' => Http::response(['keys' => [
                    self::key()['jwk'],
                    ['use' => 'enc', 'alg' => 'RSA-OAEP', 'kid' => 'encryption-key'] + self::otherKey()['jwk'],
                ]]),
                self::ISSUER.'/protocol/openid-connect/token' => $provider->tokenResponse($request),
                default => $provider->others === null ? null : ($provider->others)($request),
            };
        });

        return $provider;
    }

    /**
     * The claims of a person with the given roles for the client.
     *
     * @return array<string, mixed>
     */
    public function person(string $subject, string $email, string ...$roles): array
    {
        $now = now()->getTimestamp();

        return [
            'iss' => self::ISSUER,
            'sub' => $subject,
            'aud' => $this->clientId,
            'azp' => $this->clientId,
            'iat' => $now,
            'exp' => $now + 300,
            'email' => $email,
            'email_verified' => true,
            'name' => 'Test '.$subject,
            'preferred_username' => $subject,
            'resource_access' => [$this->clientId => ['roles' => $roles], 'account' => ['roles' => ['manage-account']]],
        ];
    }

    /** @param array<string, mixed> $claims */
    public function sign(array $claims): string
    {
        return JWT::encode($claims, self::key()['pem'], 'RS256', 'test-key');
    }

    /** @param array<string, mixed> $claims */
    public function signWithUnknownKey(array $claims): string
    {
        return JWT::encode($claims, self::otherKey()['pem'], 'RS256', 'unknown-key');
    }

    /** Signed with another key, but naming the provider's key: the signature does not match. */
    public function signWithWrongKey(array $claims): string
    {
        return JWT::encode($claims, self::otherKey()['pem'], 'RS256', 'test-key');
    }

    private function tokenResponse(Request $request): mixed
    {
        $this->tokenRequests[] = $request;
        if ($request['grant_type'] === 'refresh_token') {
            if ($this->refuseRefresh || $request['refresh_token'] !== $this->refreshToken) {
                return Http::response(['error' => 'invalid_grant'], 400);
            }
            $this->refreshes++;
            // Like Keycloak, a refresh gives a new refresh token as well.
            $this->refreshToken = 'refresh-'.($this->refreshes + 1);

            return Http::response(['access_token' => 'access-'.($this->refreshes + 1), 'token_type' => 'Bearer', 'expires_in' => 300, 'refresh_token' => $this->refreshToken]);
        }
        $token = $this->nextIdToken;
        $this->nextIdToken = null;
        if ($token === null || $request['grant_type'] !== 'authorization_code') {
            return Http::response(['error' => 'invalid_grant'], 400);
        }
        $this->refreshToken = 'refresh-1';

        return Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 300, 'refresh_token' => 'refresh-1', 'id_token' => $token]);
    }

    /** @return array{pem: string, jwk: array<string, string>} */
    private static function key(): array
    {
        return self::$key ??= self::generate('test-key');
    }

    /** @return array{pem: string, jwk: array<string, string>} */
    private static function otherKey(): array
    {
        return self::$otherKey ??= self::generate('unknown-key');
    }

    /** @return array{pem: string, jwk: array<string, string>} */
    private static function generate(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('OpenSSL could not make a test key.');
        }
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['pem' => $pem, 'jwk' => ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]];
    }
}
