<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Account\MailProvider;
use App\Domain\Trait\TimestampableTrait;
use App\Infrastructure\Doctrine\Type\EncryptedStringType;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Credentials an administrator stores once so plMail reaches mailboxes of a
 * Microsoft 365 or Google Workspace organisation without anybody's personal
 * sign-in (#599, #1083).
 *
 * Microsoft: an Entra app registration with application permissions, used
 * with the client-credentials grant — tenant, client ID and client secret.
 *
 * Google: a service account with domain-wide delegation, which signs a JWT
 * naming the mailbox it acts as — the whole JSON key is kept as the secret,
 * its client_email as the client ID.
 *
 * An account tied to one gets its tokens from here and has no refresh token.
 */
#[ORM\Entity(repositoryClass: OrganisationSignInRepository::class)]
#[ORM\Table(name: 'organisation_sign_in')]
#[ORM\UniqueConstraint(name: 'uniq_organisation_sign_in_name', columns: ['name'])]
#[ORM\HasLifecycleCallbacks]
class OrganisationSignIn
{
    use TimestampableTrait;

    public const int NAME_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 32, enumType: MailProvider::class)]
    public private(set) MailProvider $provider;

    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    public string $name;

    /** Microsoft only: the directory (tenant) ID or a verified domain. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $tenant = null;

    /** Microsoft: the application (client) ID. Google: the service account's address. */
    #[ORM\Column(length: 255)]
    public string $clientId = '';

    /** Microsoft: the client secret. Google: the service account's JSON key. */
    #[ORM\Column(type: EncryptedStringType::NAME)]
    public string $secret = '';

    /**
     * Whether the organisation granted calendars and contacts too. Google asks
     * for exactly the scopes it was granted, and a token request naming one
     * more is refused whole, so this is the administrator's statement of it.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $collections = false;

    public function __construct(MailProvider $provider, string $name)
    {
        $this->provider = $provider;
        $this->name     = $name;
    }

    /**
     * The service account's private key and token address, from its JSON key.
     *
     * @return array{clientEmail: string, privateKey: string, tokenUri: string}|null
     */
    public static function parseGoogleKey(string $json): ?array
    {
        try {
            $key = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (false === is_array($key)
            || 'service_account' !== ($key['type'] ?? null)
            || false === is_string($key['client_email'] ?? null) || '' === $key['client_email']
            || false === is_string($key['private_key'] ?? null) || false === str_contains($key['private_key'], 'PRIVATE KEY')
        ) {
            return null;
        }

        $tokenUri = $key['token_uri'] ?? null;

        return [
            'clientEmail' => $key['client_email'],
            'privateKey'  => $key['private_key'],
            'tokenUri'    => is_string($tokenUri) && str_starts_with($tokenUri, 'https://') ? $tokenUri : 'https://oauth2.googleapis.com/token',
        ];
    }
}
