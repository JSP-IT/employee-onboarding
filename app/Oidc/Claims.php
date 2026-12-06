<?php

namespace App\Oidc;

/** What the application uses from a verified ID token or access token. */
final readonly class Claims
{
    /** @param list<string> $roles The person's roles for this application's client. */
    public function __construct(
        public string $subject,
        public string $email,
        public bool $emailVerified,
        public string $name,
        public array $roles,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  The token's claims.
     *
     * @throws InvalidToken when the token has no subject.
     */
    public static function fromPayload(array $payload, string $clientId): self
    {
        $subject = $payload['sub'] ?? null;
        if (! is_string($subject) || $subject === '') {
            throw new InvalidToken('The token has no subject.');
        }

        // Some providers send email_verified as a string.
        $verified = $payload['email_verified'] ?? false;
        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        if ($name === '' && is_string($payload['preferred_username'] ?? null)) {
            $name = trim($payload['preferred_username']);
        }

        $roles = $payload['resource_access'][$clientId]['roles'] ?? [];

        return new self(
            subject: $subject,
            email: is_string($payload['email'] ?? null) ? trim($payload['email']) : '',
            emailVerified: $verified === true || $verified === 'true',
            name: $name,
            roles: is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [],
        );
    }
}
