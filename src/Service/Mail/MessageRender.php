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
        /** This reader pressed "Show images" on this message, and it is kept for them. */
        public readonly bool             $imagesShownHere = false,
        /**
         * This reader's own "Show as sent" (true) or "Show dark" (false) on
         * this message; null when they chose neither and the list decides.
         */
        public readonly ?bool            $shownAsSentHere = null,
        /** shownAsSentStopDomain, for the image allowlist. */
        public readonly ?string          $trustedStopDomain = null,
    ) {
    }

    /**
     * Whether to offer "Show images": there is something to show, and it is
     * not already showing.
     */
    public bool $offersImages {
        get => false === $this->imagesAllowed && $this->content->blocked > 0;
    }

    /**
     * Whether to offer "Block images": they show because this reader said so,
     * on the message or for its sender. Not for the reader's own mail, nor for
     * "Always show remote images", where nobody was asked about this one.
     */
    public bool $offersBlocking {
        get => true === $this->imagesAllowed && $this->content->allowed > 0 && ($this->senderTrusted || $this->imagesShownHere);
    }

    /** Whether the sender is on the user's allowlist, by address or by domain. */
    public bool $senderTrusted {
        get => null !== $this->trustedBy;
    }

    /**
     * Whether a dark reading pane starts this message as sent: what this
     * reader chose for it, else whether its sender is on their list
     * (SenderExceptionPurpose::AsSent).
     */
    public bool $startsAsSent {
        get => $this->shownAsSentHere ?? null !== $this->shownAsSentBy;
    }

    public bool $hasWarning {
        get => $this->inSpam || null !== $this->mismatch;
    }
}
