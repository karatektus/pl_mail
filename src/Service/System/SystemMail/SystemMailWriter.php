<?php

declare(strict_types=1);

namespace App\Service\System\SystemMail;

use App\Entity\User\User;
use App\Service\Setup\PublicUrlSetting;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words of plMail's own mail (#97), in the recipient's language.
 *
 * Somebody who has never signed in has no language of their own yet; their
 * invitation is written in the language of the administrator who sent it, the
 * best guess there is for a colleague. Plain text: a link and three sentences
 * need no HTML, and plain text is what spam filters trust most from a sender
 * that only sends this.
 *
 * Only To, Subject and the body are set here; SystemMailer sets From.
 */
final readonly class SystemMailWriter
{
    public function __construct(
        private TranslatorInterface $translator,
        private PublicUrlSetting    $publicUrl,
    ) {
    }

    public function test(User $admin): Email
    {
        return $this->email($admin, 'test', [], $admin->locale);
    }

    public function invitation(User $user, string $link, DateTimeImmutable $expiresAt, ?User $inviter): Email
    {
        return $this->email($user, 'invitation', [
            '%link%'    => $link,
            '%inviter%' => null !== $inviter ? trim($inviter->nameFirst . ' ' . $inviter->nameLast) : $this->instance(),
            '%expires%' => self::when($expiresAt, $user->timezone ?? $inviter?->timezone),
        ], $user->locale ?? $inviter?->locale);
    }

    public function reset(User $user, string $link, DateTimeImmutable $expiresAt): Email
    {
        return $this->email($user, 'reset', [
            '%link%'    => $link,
            '%expires%' => self::when($expiresAt, $user->timezone),
        ], $user->locale);
    }

    /** @param array<string, string> $parameters */
    private function email(User $to, string $kind, array $parameters, ?string $locale): Email
    {
        $parameters += [
            '%instance%' => $this->instance(),
            '%email%'    => (string) $to->email,
            '%name%'     => (string) $to->nameFirst,
        ];

        return new Email()
            ->to(new Address((string) $to->email, trim($to->nameFirst . ' ' . $to->nameLast)))
            ->subject($this->translator->trans('system_mail.' . $kind . '.subject', $parameters, null, $locale))
            ->text($this->translator->trans('system_mail.' . $kind . '.body', $parameters, null, $locale) . "\n");
    }

    /** The moment a link runs out, in the reader's time zone where there is one. */
    private static function when(DateTimeImmutable $moment, ?string $timezone): string
    {
        try {
            $zone = new DateTimeZone($timezone ?? 'UTC');
        } catch (\Exception) {
            $zone = new DateTimeZone('UTC');
        }

        return $moment->setTimezone($zone)->format('Y-m-d H:i T');
    }

    /** The install as people know it: its address without the scheme. */
    private function instance(): string
    {
        $url = (string) $this->publicUrl->current();

        return '' !== $url ? (string) preg_replace('#^https?://#', '', rtrim($url, '/')) : 'plMail';
    }
}
