<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\OwnAddressHelper;
use App\Domain\Helper\RecipientHeaderHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;

/**
 * Builds the draft that answers a message: reply, reply-all and forward.
 *
 * Extracted from ComposeController, which is where it was written and not
 * where it belongs — none of this touches a Request, a Form or a Response. It
 * decides what a reply *is*: who it goes to, what its subject becomes, which
 * References it inherits, and how the original is quoted underneath.
 *
 * Which matters beyond tidiness, because there is a second answer to that
 * question in the codebase. JmapDraftWriter builds drafts for every non-browser
 * client, and its own docblock says it mirrors the controller — a copy that has
 * already drifted. Anything the two must agree on belongs somewhere they can
 * both reach; this is the first piece to arrive.
 *
 * The returned draft is unmanaged. Persisting it, filing it into Drafts and
 * recording the JMAP state change are separate jobs and stay separate.
 */
final class ReplyDraftBuilder
{
    public function __construct(
        private readonly SignatureProvider $signatures,
        private readonly MailBodySanitizer $sanitizer,
        private readonly ReplyFromResolver $replyFrom = new ReplyFromResolver(),
        private readonly DefaultBccProvider $defaultBcc = new DefaultBccProvider(),
        private readonly DefaultReplyToProvider $defaultReplyTo = new DefaultReplyToProvider(),
    ) {
    }

    /**
     * @param bool $replyAll copy in everyone the original was addressed to,
     *                       minus the sender's own addresses
     */
    public function reply(Message $original, Account $account, bool $replyAll = false): Message
    {
        $draft = $this->draft($original, $account, 'Re', 'reply');

        [$draft->toAddresses, $draft->ccAddresses] = $this->recipients($original, $draft->fromAddress, $replyAll);

        $this->linkToOriginal($draft, $original);

        // After the recipients, so an address the reply already goes to is
        // not copied a second time — see DefaultBccProvider::applyTo().
        $this->applyDefaults($draft, $account);

        return $draft;
    }

    /**
     * Whether Reply all would reach anyone Reply does not (#1139).
     *
     * Asked by the templates before they draw a Reply all button, and answered
     * by the same code that builds the draft, which is the point. The buttons
     * used to count To plus Cc on the original, the user's own addresses
     * included: a mail sent to two of the user's aliases showed Reply all,
     * and it then built a plain reply, because both aliases were taken out
     * again. A button that agrees with the draft cannot do that.
     *
     * Against the original's own mailbox, which is the one a reply starts on
     * whenever the reader may reply at all — and a reader who may not is
     * shown neither button.
     */
    public function replyAllAdds(Message $original): bool
    {
        return [] !== $this->replyAllCc($original);
    }

    /**
     * Whom Reply all copies in: replyAllAdds() with the names, for a client
     * that opens the reply itself (Email/get's `replyAllCc`).
     *
     * @return list<array<string,mixed>>
     */
    public function replyAllCc(Message $original): array
    {
        [, $cc] = $this->recipients($original, $this->replyFrom->addressFor($original, $original->account), replyAll: true);

        return $cc;
    }

    /**
     * Who a reply goes to, and who it copies in.
     *
     * Reply never copies anyone, so whatever the Cc of a reply-all holds is
     * exactly what Reply all adds — replyAllAdds() relies on that.
     *
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>} To, Cc
     */
    private function recipients(Message $original, ?string $from, bool $replyAll): array
    {
        // The account's aliases, the catch-all addresses this mail came in
        // for, and the address the reply goes out from — not every address at
        // a catch-all domain, where a colleague with a mailbox of their own
        // would be dropped from the reply. See OwnAddressHelper.
        $own = OwnAddressHelper::forMessage($original);

        if (null !== $from) {
            $own[] = $from;
        }

        // Answering mail you sent yourself is continuing that conversation with
        // the people you wrote to — every client does this, and without it
        // Reply on a message in Sent addressed the reply to you.
        if (true === OwnAddressHelper::sentByAccount($original) && [] !== $this->withoutOwn($original->toAddresses ?? [], $own)) {
            return [
                $this->withoutOwn($original->toAddresses ?? [], $own),
                true === $replyAll ? $this->withoutOwn($original->ccAddresses ?? [], $own) : [],
            ];
        }

        $to = $this->replyAddresses($original);

        return [
            $to,
            true === $replyAll ? $this->withoutAddresses($this->everyoneElse($original, $own), $to) : [],
        ];
    }

    /**
     * Where the sender asked for answers to go: Reply-To when the mail has
     * one, From otherwise.
     *
     * Reply-To is the sender's explicit instruction (RFC 5322 §3.6.2) — a
     * mailing list routing answers to the list, a support desk to its ticket
     * address, a no-reply sender to the person behind it. Ignoring it sent
     * replies to exactly the address the sender had said not to use.
     *
     * Read from the stored header bag, which every ingest path keeps.
     *
     * @return list<array<string,mixed>>
     */
    private function replyAddresses(Message $original): array
    {
        $replyTo = RecipientHeaderHelper::addresses($original->headers ?? [], 'reply-to');

        if ([] !== $replyTo) {
            return $replyTo;
        }

        return [[
            'name'    => $original->fromName ?? '',
            'address' => $original->fromAddress ?? '',
        ]];
    }

    /**
     * A list of addresses minus the account's own.
     *
     * @param array<array<string,mixed>> $addresses
     * @param list<string>               $own       lowercased
     *
     * @return list<array<string,mixed>>
     */
    private function withoutOwn(array $addresses, array $own): array
    {
        return array_values(array_filter(
            $addresses,
            static fn (array $address): bool => false === in_array(strtolower($address['address'] ?? ''), $own, true),
        ));
    }

    /**
     * The Cc of a reply-all minus anyone already in its To — a Reply-To naming
     * a list the mail was also addressed to would otherwise put the list in
     * both.
     *
     * @param list<array<string,mixed>>  $addresses
     * @param array<array<string,mixed>> $already
     *
     * @return list<array<string,mixed>>
     */
    private function withoutAddresses(array $addresses, array $already): array
    {
        $taken = array_map(
            static fn (array $address): string => strtolower($address['address'] ?? ''),
            $already,
        );

        return array_values(array_filter(
            $addresses,
            static fn (array $address): bool => false === in_array(strtolower($address['address'] ?? ''), $taken, true),
        ));
    }

    /**
     * Put a draft into the conversation it answers, and into its header chain.
     *
     * Separate from reply() because a reply written in the browser is built
     * twice: once when the window opens, and again when the first autosave
     * POSTs to a route with no message id and the server builds a brand new
     * Message. Without this the second one would have lost the thread and the
     * In-Reply-To the first was created with, and the reply would arrive as a
     * conversation of its own.
     */
    public function linkToOriginal(Message $draft, Message $original): void
    {
        // A reply belongs to the conversation it answers. A forward starts one,
        // which is why only replies come through here.
        if (null !== $original->thread) {
            $draft->thread = $original->thread;
        }

        // Whatever the draft already carries wins: it was linked when the
        // window opened, and the original this is being re-derived from is the
        // same message anyway.
        if ([] !== ($draft->inReplyTo ?? [])) {
            return;
        }

        // in-reply-to is the one header a threading client keys on, and
        // references is the chain it walks when in-reply-to is missing. Both
        // are filtered because a message synced without a Message-ID would
        // otherwise contribute a null to the chain.
        $draft->inReplyTo  = array_filter([$original->messageId]);
        $draft->references = array_values(array_unique(array_merge(
            $original->references ?? [],
            array_filter([$original->messageId]),
        )));
    }

    /**
     * Unsigned on purpose. A forward's content is the mail being passed on,
     * and most forwards ship with a one-liner or nothing at all above it —
     * a signature block would outweigh the sender's own words on nearly every
     * one, and deleting it was the first edit most forwards started with.
     * Anyone signing a forward is writing enough to sign, and can insert it.
     */
    public function forward(Message $original): Message
    {
        $draft = $this->draft($original, $original->account, 'Fwd', 'forward', signed: false);

        $draft->toAddresses = [];

        // Unsigned, but not uncopied: the Bcc is a record of what left the
        // mailbox, and a forward leaves it like anything else.
        $this->applyDefaults($draft, $original->account);

        return $draft;
    }

    /**
     * A forward that carries the originals as .eml files instead of quoting
     * one (#1199). ForwardAsAttachment attaches them once the draft is saved.
     *
     * No quote, and unsigned for the reason forward() is: the files are the
     * content, and what goes above them is a line or nothing. "Fwd:" and the
     * subject when there is one message; nothing when there are several, as
     * no one subject names them and the sender is better placed to write one
     * than a list of the first.
     *
     * Not threaded, like any forward: it starts a conversation of its own.
     *
     * @param list<Message> $originals at least one; the first decides the From
     */
    public function forwardAsAttachment(array $originals, ?Account $account): Message
    {
        $first = $originals[0];
        $from  = null !== $account ? $this->replyFrom->addressFor($first, $account) : null;

        $draft                 = new Message();
        $draft->account        = $account;
        $draft->fromAddress    = $from;
        $draft->subject        = 1 === count($originals) ? $this->prefixSubject('Fwd', $first->subject) : null;
        $draft->bodyHtml       = '';
        $draft->hasAttachments = false;
        $draft->toAddresses    = [];

        if (null !== $account) {
            $this->applyDefaults($draft, $account);
        }

        return $draft;
    }

    /**
     * Everyone the original reached except the person now answering it.
     *
     * Compared against every address that is the user's in this mail rather
     * than the primary one: an alias is still the user, and replying to all
     * should not put them in their own Cc.
     *
     * @param list<string> $own lowercased
     *
     * @return list<array<string,mixed>>
     */
    private function everyoneElse(Message $original, array $own): array
    {
        return $this->withoutOwn(
            array_merge($original->toAddresses ?? [], $original->ccAddresses ?? []),
            $own,
        );
    }

    private function draft(Message $original, ?Account $account, string $prefix, string $mode, bool $signed = true): Message
    {
        // No lead of its own when unsigned: quote() opens with the empty
        // paragraph that is the writing space, so the unsigned body already
        // starts with somewhere to type — a second one would render as a
        // blank line above the caret.
        // Chosen before the signature, because the signature follows it: an
        // alias with a sign-off of its own signs the reply it sends.
        $from = null !== $account ? $this->replyFrom->addressFor($original, $account) : null;
        $lead = $signed ? $this->signature($account, $from) : '';

        $draft                 = new Message();
        $draft->account        = $account;
        // Null when the original names none of the account's addresses, which
        // leaves the window on the primary one — SenderResolver::tokenFor()
        // reads this back when it pre-selects From.
        $draft->fromAddress    = $from;
        $draft->subject        = $this->prefixSubject($prefix, $original->subject);
        $draft->bodyHtml       = $lead . $this->quote($original, $mode);
        $draft->hasAttachments = false;

        return $draft;
    }

    /**
     * The sender's signature, ABOVE the quoted original.
     *
     * Above rather than below, because below the quote it is not a sign-off on
     * this reply — it is a footnote under someone else's mail, and on a long
     * thread it ends up several screens away from anything the sender wrote.
     *
     * With its own empty paragraph in front, which is load-bearing rather than
     * spacing: the composer puts the caret in the body's FIRST editable node,
     * so a body starting with the signature block starts with the caret inside
     * the signature — and the first thing typed becomes part of it, then
     * disappears the next time the sender is changed and the block is
     * replaced. The paragraph is the writing space; the signature follows it;
     * the quote follows that. Exactly the arrangement every other mail client
     * uses.
     *
     * For the address the reply goes out from — ReplyFromResolver's answer —
     * and the account's display address when there is none, which is the
     * option the window then opens on. Picking a different From afterwards
     * swaps the block, which is what the `data-pl-signature` marker on it is
     * for.
     */
    private function signature(?Account $account, ?string $from = null): string
    {
        if (null === $account) {
            return '';
        }

        // Only replies come through here signed; forwards pass $signed = false.
        $block = $this->signatures->blockFor($account, $from ?? $account->displayAddress, reply: true);

        return '' === $block ? '' : '<div><br></div>' . $block;
    }

    /**
     * "Re: Re: Re:" is noise, so a subject already answering something keeps
     * the one prefix it has. A forward is not the same case: forwarding a reply
     * is a different act from replying again, and "Fwd: Re: x" says so.
     */
    private function prefixSubject(string $prefix, ?string $subject): string
    {
        $subject = trim($subject ?? '');

        if ('' === $subject) {
            return $prefix.': ';
        }

        if (1 === preg_match('/^(re|fwd?)\s*:\s*/i', $subject) && 're' === strtolower($prefix)) {
            return $subject;
        }

        return $prefix.': '.$subject;
    }

    /**
     * The original, rendered underneath the empty space the reply is written in.
     *
     * `data-quoted` marks the whole block — attribution line included — so the
     * editor can collapse it and the autosave guard can tell the user's own
     * writing from the mail they are answering.
     *
     * A message with no HTML body is escaped and line-broken rather than
     * dropped; a plain-text mail is still worth quoting.
     */
    private function quote(Message $original, string $mode): string
    {
        $date     = $original->receivedAt?->format('D, M j, Y \a\t g:i a') ?? '';
        $fromName = htmlspecialchars($original->fromName ?? '', ENT_QUOTES, 'UTF-8');
        $fromAddr = htmlspecialchars($original->fromAddress ?? '', ENT_QUOTES, 'UTF-8');
        $from     = '' !== $fromName ? "{$fromName} &lt;{$fromAddr}&gt;" : $fromAddr;

        // Sanitised, NOT `bodyHtml` raw. This is the sender's own HTML, and the
        // draft it lands in is rendered by the compose window into the app's
        // own document — with `|raw`, into a contenteditable, outside the
        // sandboxed frame the read path is so careful about. A mail carrying
        // `<img src=x onerror=…>` was therefore inert while it was being read
        // and ran the moment the recipient pressed Reply, in a session that can
        // mint an API token. The read path had this right all along; the answer
        // path reached for the wrong one of the two body fields, two layers
        // away from the sandbox and no longer looking like a security decision.
        //
        // The raw field sanitised rather than the already-clean `bodyHtmlSafe`,
        // because that field has its `cid:` references rewritten into app URLs
        // and quoting it would need InlineImageRewriter::toCid() on the way
        // back out. sanitizeQuotedBody() rather than sanitizeFragment(), which
        // dropped the src of every `cid:` image: the quote lost its embedded
        // pictures without a trace (#1206). ForwardedAttachments::embed()
        // copies the parts those references name.
        $html = $this->sanitizer->sanitizeQuotedBody($original->bodyHtml);
        $text = trim($original->bodyText ?? '');
        $body = '' !== $html ? $html : nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));

        // Encrypted mail has no body here to quote. The composer decrypts the
        // original in the browser and puts it where this marker stands
        // (assets/controllers/compose/encryption_controller.js) — the quote
        // never reaches the server, and the draft it is part of is sealed
        // before it is saved. OpenPGP and S/MIME alike: the browser opens both.
        if (true === $original->crypto?->isEncrypted() && null !== $original->id) {
            $body = sprintf('<div data-quote-sealed="%d"></div>', $original->id);
        }

        if ('reply' === $mode) {
            return <<<HTML
                <div><br></div>
                <div data-quoted="1">
                    <div style="font-size:0.85em;color:#555;margin-bottom:0.25em">
                        On {$date}, {$from} wrote:
                    </div>
                    <blockquote style="border-left:2px solid #e0e0e0;margin:0;padding-left:0.75em;color:#555">
                        {$body}
                    </blockquote>
                </div>
                HTML;
        }

        $subject = htmlspecialchars($original->subject ?? '', ENT_QUOTES, 'UTF-8');
        $to      = implode(', ', array_map(
            static fn (array $a): string => htmlspecialchars(
                '' !== ($a['name'] ?? '') ? $a['name'].' <'.$a['address'].'>' : ($a['address'] ?? ''),
                ENT_QUOTES,
                'UTF-8',
            ),
            $original->toAddresses ?? [],
        ));

        return <<<HTML
            <div><br></div>
            <div data-quoted="1" style="border-top:1px solid #e0e0e0;padding-top:0.75em;margin-top:0.5em;font-size:0.85em;color:#555">
                <p style="margin:0 0 0.25em"><strong>---------- Forwarded message ----------</strong></p>
                <p style="margin:0 0 0.1em"><strong>From:</strong> {$from}</p>
                <p style="margin:0 0 0.1em"><strong>Date:</strong> {$date}</p>
                <p style="margin:0 0 0.1em"><strong>Subject:</strong> {$subject}</p>
                <p style="margin:0 0 0.75em"><strong>To:</strong> {$to}</p>
                <div>{$body}</div>
            </div>
            HTML;
    }

    /**
     * The From address's default Bcc and Reply-To. The Reply-To is its own,
     * never the original's, which was somebody else's (#1237).
     */
    private function applyDefaults(Message $draft, Account $account): void
    {
        $this->defaultBcc->applyTo($draft, $account, $draft->fromAddress);
        $this->defaultReplyTo->applyTo($draft, $account, $draft->fromAddress);
    }
}
