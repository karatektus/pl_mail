<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\SenderException;

/**
 * Everything a template needs to render one message body safely, decided once.
 *
 * Exists so that no Twig file has to ask a security question. A template that
 * can call `blocker.rewrite(...)` is a template that can forget to, and the
 * failure mode of forgetting is silent — the mail renders perfectly and the
 * tracking pixels fire.
 */
final class MessageRender
{
    /**
     * Readonly per property rather than on the class: the two virtual
     * properties below are hooks, and PHP forbids hooks on a readonly class.
     */
    public function __construct(
        /** The body, already blocked or already proxied. Safe to output raw. */
        public readonly RemoteContent    $content,
        /** Whether remote content was loaded (through the proxy) this render. */
        public readonly bool             $imagesAllowed,
        /**
         * The allowlist entry that trusts the sender — their address, a
         * pattern such as `invoice+*@stripe.com`, or `*@domain` (#807) — or
         * null when none does.
         */
        public readonly ?string          $trustedBy,
        public readonly bool             $inSpam,
        public readonly ?SenderMismatch  $mismatch,
        /** The `sandbox` attribute value for the reading frame. */
        public readonly string           $sandbox,
        /** The frame's own Content-Security-Policy, for its <meta>. */
        public readonly string           $csp,
        /**
         * The frame's own height-and-hover script, embedded verbatim.
         *
         * Authorised by its HASH in both policies rather than by a nonce — see
         * MessageFrameScript for why a nonce cannot work here at all.
         */
        public readonly string           $frameScript,
        /** Plain-text fallback, when the message has no HTML body. */
        public readonly ?string          $text,
        /**
         * The sender's domain, when the images bar may offer to trust all of
         * it (#807); null when it may not. See MessageRenderer::trustableDomain().
         */
        public readonly ?string          $trustableDomain = null,
        public readonly ?string          $shownAsSentBy = null,
        /**
         * The domain whose "everyone at" entry Stop would remove with the
         * rest (#1181): the entry shown, or one beside a narrower entry that
         * is. Null when no domain entry covers the sender.
         */
        public readonly ?string          $shownAsSentStopDomain = null,
        /** "Show images" was pressed on this message and is kept for it. */
        public readonly bool             $imagesShownHere = false,
        /** "Show as sent" was pressed on this message and is kept for it. */
        public readonly bool             $shownAsSentHere = false,
    ) {
    }

    /**
     * Whether to offer the "Show images" bar: there is something to show, and
     * it is not already showing.
     */
    public bool $offersImages {
        get => false === $this->imagesAllowed && $this->content->blocked > 0;
    }

    /** Whether the sender is on the user's allowlist, by address or by domain. */
    public bool $senderTrusted {
        get => null !== $this->trustedBy;
    }

    /** Whether that entry is a whole domain, for the line under the message. */
    public bool $trustedByDomain {
        get => null !== $this->trustedBy && str_starts_with($this->trustedBy, SenderException::DOMAIN_PREFIX);
    }

    /** Whether that entry is a pattern, which the line names as it was written. */
    public bool $trustedByPattern {
        get => null !== $this->trustedBy && SenderException::isPatternEntry($this->trustedBy);
    }

    /** The domain the entry covers, without its `*@`. */
    public ?string $trustedDomain {
        get => true === $this->trustedByDomain ? substr((string) $this->trustedBy, strlen(SenderException::DOMAIN_PREFIX)) : null;
    }

    /**
     * Whether a dark reading pane starts this message as sent: its sender is
     * on the list (SenderExceptionPurpose::AsSent), or it was shown so itself.
     */
    public bool $startsAsSent {
        get => null !== $this->shownAsSentBy || $this->shownAsSentHere;
    }

    /** The entry's domain when a whole domain is shown as sent, else null. */
    public ?string $shownAsSentDomain {
        get => null !== $this->shownAsSentBy && str_starts_with($this->shownAsSentBy, SenderException::DOMAIN_PREFIX)
            ? substr($this->shownAsSentBy, strlen(SenderException::DOMAIN_PREFIX))
            : null;
    }

    public bool $shownAsSentByPattern {
        get => null !== $this->shownAsSentBy && SenderException::isPatternEntry($this->shownAsSentBy);
    }

    public bool $hasWarning {
        get => $this->inSpam || null !== $this->mismatch;
    }
}
