<?php

declare(strict_types=1);

namespace App\Service\Oidc;

/**
 * Who the provider says signed in, once every claim has been checked.
 */
final readonly class OidcIdentity
{
    public function __construct(
        public string $issuer,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $givenName,
        public ?string $familyName,
        public ?string $name,
        /**
         * The values of the groups claim (#979), or null when it was not read:
         * no claim is configured, or the provider did not send it. Null and an
         * empty list are different answers — an empty list says the person is
         * in no group and takes them out of every group that follows single
         * sign-on, null leaves their memberships alone. A provider that stops
         * sending the claim because a scope or mapper went missing must not
         * empty every group on the next morning's sign-ins.
         *
         * @var list<string>|null
         */
        public ?array $groups = null,
    ) {
    }

    /**
     * @param array<string, mixed> $claims      the ID token's, merged with userinfo's
     * @param string               $groupsClaim where the groups are, empty for nowhere
     */
    public static function fromClaims(string $issuer, array $claims, string $groupsClaim = ''): self
    {
        $string = static fn (mixed $value): ?string => is_string($value) && '' !== trim($value) ? trim($value) : null;

        // A boolean by the specification, and a string "true" in the wild:
        // some providers serialise every claim from a template. Anything else
        // — absent, null, "false", 1 — is not a promise the address is theirs.
        $verified = $claims['email_verified'] ?? null;

        return new self(
            issuer: $issuer,
            subject: (string) $claims['sub'],
            email: $string($claims['email'] ?? null),
            emailVerified: true === $verified || 'true' === $verified,
            givenName: $string($claims['given_name'] ?? null),
            familyName: $string($claims['family_name'] ?? null),
            name: $string($claims['name'] ?? null),
            groups: '' === trim($groupsClaim) ? null : self::groups($claims, trim($groupsClaim)),
        );
    }

    /**
     * The claim's values as a list of names.
     *
     * Looked up as written first, then as a dotted path: Keycloak puts roles
     * under `realm_access.roles`, and a claim whose own name contains a dot
     * (a URL-shaped one, as Zitadel's are) must still be found whole. A list
     * is the usual shape; a single string is one group, not a list to split,
     * since a group's name may well contain a comma or a space.
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>|null null when the claim is not there at all
     */
    private static function groups(array $claims, string $path): ?array
    {
        if (array_key_exists($path, $claims)) {
            $value = $claims[$path];
        } else {
            $value = $claims;

            foreach (explode('.', $path) as $step) {
                if (false === is_array($value) || false === array_key_exists($step, $value)) {
                    return null;
                }

                $value = $value[$step];
            }
        }

        if (null === $value) {
            return [];
        }

        $values = is_array($value) ? $value : [$value];
        $names  = [];

        foreach ($values as $item) {
            if ((is_string($item) || is_int($item)) && '' !== trim((string) $item)) {
                $names[] = trim((string) $item);
            }
        }

        return array_values(array_unique($names));
    }
}
