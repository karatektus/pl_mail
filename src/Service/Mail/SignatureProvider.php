<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\Mail\EmailAlias;
use App\Service\Template\SignaturePresets;
use Dom\HTMLDocument;

/**
 * Which signature an address signs with, and what that looks like in a body.
 *
 * One class because there are four callers who must reach the same answer —
 * the compose window seeding a new draft, ReplyDraftBuilder seeding a reply,
 * the From switch swapping one signature for another in the browser, and
 * "Identity/get" publishing it to a phone — and a signature re-derived per
 * caller is a signature that eventually differs per caller. A user who sees
 * one sign-off in the composer and another in the mail that arrives has been
 * lied to by whichever of the two was wrong.
 *
 * TWO LEVELS, AND THE DIFFERENCE BETWEEN "NOTHING" AND "NOT SAID"
 * ───────────────────────────────────────────────────────────────
 * Account::SETTING_SIGNATURE is the account's, and
 * Account::signatureAliasSetting($id) overrides it for one address. The
 * override is read by the key's PRESENCE, not by its value: an absent key
 * means the alias never had an opinion and inherits, while a key holding the
 * empty string means the alias deliberately signs with nothing. Collapsing
 * those two into "empty means inherit" would make it impossible to have one
 * unsigned address on a signed account, which is exactly what a personal
 * alias on a work mailbox wants.
 *
 * THE WRAPPER
 * ───────────
 * A signature in a body is wrapped in `<div class="pl-signature"
 * data-pl-signature>`. That marker is the whole mechanism behind replacing a
 * signature rather than accumulating them: the toolbar button and the From
 * switch both look for it and swap its contents, so switching From five times
 * leaves one signature and not five. It rides along into the sent mail, which
 * is harmless — it is a div with a class, and it is also what lets a reply to
 * our own mail be recognised later if anything ever wants to.
 *
 * The wrapper is added HERE and never comes out of the sanitiser, because the
 * sanitiser's allow-list drops class and data- attributes. Stored signatures
 * are therefore always the inner HTML alone.
 *
 * A REPLY MAY SIGN DIFFERENTLY (#695)
 * ────────────────────────────────────
 * Account::SETTING_REPLY_SIGNATURE takes the account signature's place for
 * replies, with the same reading by presence: absent falls through to the
 * account signature, empty signs with nothing. An address with its own
 * signature keeps it for replies too — the override is about the address,
 * and an address that wants something shorter for replies can say so there.
 * Forwards are not replies and are not signed at all (ReplyDraftBuilder).
 *
 * THE ORGANISATION'S PRESET (#1060)
 * ─────────────────────────────────
 * Last in the chain: where the person writing set nothing — no signature of
 * their own for a shared mailbox, none for the address, none for the account
 * — their signature preset is used, filled in for the address being sent
 * from. An address deliberately signing with nothing still signs with
 * nothing. When the policy "Edit signature" is off for the person, the preset
 * is fixed and comes first: nothing they stored is used. See
 * SignaturePresets for which preset is whose.
 */
final readonly class SignatureProvider
{
    public function __construct(
        private MailBodySanitizer         $sanitizer,
        private ?Security                 $security = null,
        private ?SharedMailboxPreferences $shared = null,
        private ?SignaturePresets         $presets = null,
    ) {
    }

    /**
     * The signature HTML in force for one sending address, or null when that
     * address signs with nothing.
     *
     * The address is matched against the account's aliases the same way the
     * From selector's token carries it — an address string, not an alias id —
     * because that is what ComposeType puts in the choice value and what comes
     * back on the POST.
     */
    public function htmlFor(Account $account, ?string $address, bool $reply = false): ?string
    {
        $person = $this->person($account);

        if (null !== $person && null !== $this->presets && true === $this->presets->isFixed($person)) {
            return $this->presets->htmlFor($person, $this->sendingAddress($account, $address));
        }

        // A member of a shared mailbox signs with their own signature for it
        // when they set one (#1004); without one, with the mailbox's.
        $member = $this->memberSignature($account);

        if (null !== $member) {
            return $member;
        }

        $alias = $this->aliasFor($account, $address);

        if (null !== $alias && null !== $alias->id) {
            $override = $account->getSetting(Account::signatureAliasSetting((int) $alias->id));

            // Present-but-empty is an answer: this address signs with nothing.
            // Only an absent key falls through to the account signature.
            if (null !== $override) {
                return $this->orNull($override);
            }
        }

        if (true === $reply) {
            $forReplies = $account->getSetting(Account::SETTING_REPLY_SIGNATURE);

            // Present is an answer, empty included: replies sign with nothing,
            // and the organisation's preset is not slipped in instead.
            if (null !== $forReplies) {
                return $this->orNull($forReplies);
            }
        }

        return $this->orNull($account->getSetting(Account::SETTING_SIGNATURE))
            ?? (null === $person ? null : $this->presets?->htmlFor($person, $this->sendingAddress($account, $address)));
    }

    /**
     * Whether the signature for this account is the organisation's and may
     * not be changed — what the composer says beside it.
     */
    public function isFixedFor(Account $account): bool
    {
        $person = $this->person($account);

        return null !== $person && true === $this->presets?->isFixed($person);
    }

    /**
     * The signature for one address, wrapped and ready to sit in a body, or
     * the empty string when there is nothing to sign with.
     */
    public function blockFor(Account $account, ?string $address, bool $reply = false): string
    {
        return $this->block($this->htmlFor($account, $address, $reply));
    }

    /**
     * Wrap a signature's HTML in the marker the composer swaps on.
     *
     * `$pinned` adds a second marker, `data-pl-signature-pinned`, and it means
     * "this one was chosen, do not follow From". A template can name the
     * signature it signs with (TemplateRenderer); without the second marker
     * the first change of From would swap that choice for the new address's
     * own, which is the one thing naming it was meant to prevent. It is still
     * a `data-pl-signature` block, so there is still at most one signature in
     * a body and the toolbar button still replaces it in place.
     */
    public function block(?string $html, bool $pinned = false): string
    {
        if (null === $html || '' === trim($html)) {
            return '';
        }

        return sprintf(
            '<div class="pl-signature" data-pl-signature%s>%s</div>',
            true === $pinned ? ' data-pl-signature-pinned' : '',
            self::flushBlockquotes($html),
        );
    }

    /**
     * Every blockquote in a signature gets the margin it has in the editor,
     * written on it.
     *
     * The editor's stylesheet (Tailwind's preflight) zeroes a blockquote's
     * margin, so a signature that wraps its name in one — pasted from another
     * program, as people do — sits flush left while it is written. Nothing
     * styles the mail that goes out: the reading frame and every program a
     * recipient uses fall back to the browser default of 40px either side, and
     * the signature arrived indented in a way the sender had never seen. An
     * inline style is the only thing that travels with the mail.
     *
     * A margin the signature states for itself wins: that one shows in the
     * editor too, so the two already agree. Here rather than at
     * storage, so every signature already saved is put right as well.
     */
    private static function flushBlockquotes(string $html): string
    {
        if (false === stripos($html, '<blockquote')) {
            return $html;
        }

        try {
            $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        } catch (\Throwable) {
            return $html;
        }

        $body = $document->body;

        if (null === $body) {
            return $html;
        }

        foreach ($body->querySelectorAll('blockquote') as $quote) {
            $style = trim((string) $quote->getAttribute('style'));

            // Only the shorthand settles it. One side stated on its own still
            // leaves the others to the browser's default, and margin:0 put in
            // front of it is overridden by it for that side alone.
            if (1 === preg_match('/(^|;)\s*margin\s*:/i', $style)) {
                continue;
            }

            $quote->setAttribute('style', '' === $style ? 'margin:0' : 'margin:0;' . $style);
        }

        return $body->innerHTML;
    }

    /**
     * Clean a signature on its way into storage.
     *
     * Called by every writer — the settings panel and "Identity/set" — because
     * a signature is HTML that gets injected into every outgoing message, and
     * stored HTML is never trusted on the way in or on the way out.
     */
    public function sanitize(?string $html): string
    {
        return $this->sanitizer->sanitizeFragment($html);
    }

    /**
     * The plain-text rendering JMAP's `textSignature` is expected to carry.
     */
    public function toText(?string $html): string
    {
        if (null === $html || '' === trim($html)) {
            return '';
        }

        $text = html_entity_decode(
            strip_tags((string) preg_replace('/<(br|\/p|\/div|\/li)[^>]*>/i', "\n", $html)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );

        return trim((string) preg_replace('/[ \t]*\R\s*/u', "\n", $text));
    }

    /**
     * Every sending address of every account, keyed by the same
     * "accountId|address" token the From selector carries, mapped to the
     * ready-to-insert block.
     *
     * This is what the compose window hands the browser, so that switching
     * From swaps the signature without a round trip — the alternative is a
     * fetch on every change of a dropdown, which would put a network failure
     * in the middle of a keystroke-level interaction.
     *
     * `$reply` builds it for a reply window, whose From switch must trade in
     * reply signatures (#695).
     *
     * @param iterable<Account> $accounts
     *
     * @return array<string, string>
     */
    public function tokenMap(iterable $accounts, bool $reply = false): array
    {
        $map = [];

        foreach ($accounts as $account) {
            if (false === $account->sendEnabled) {
                continue;
            }

            $addresses = [];

            foreach ($account->sendableAliases as $alias) {
                $addresses[] = $alias->address;
            }

            if ([] === $addresses) {
                $addresses[] = $account->displayAddress ?? $account->email ?? '';
            }

            // The token a freshly opened window is pre-set with is built from
            // the account's display address (SenderResolver::token), which is
            // not always one of the alias rows — include it so the map answers
            // for the option the window actually starts on.
            $addresses[] = $account->displayAddress ?? $account->email ?? '';

            foreach ($addresses as $address) {
                if ('' === $address) {
                    continue;
                }

                $map[$account->id . '|' . $address] = $this->blockFor($account, $address, $reply);
            }

            // An address at a catch-all domain is a From option no row above
            // names — there are as many of them as there are local parts. They
            // all sign the same way, with the account's signature, so one
            // wildcard entry answers for every one of them and the composer
            // falls back to it for a token it does not find by name.
            if ([] !== $account->catchAllDomains) {
                $map[$account->id . '|*'] = $this->blockFor($account, null, $reply);
            }
        }

        return $map;
    }

    /** Who is writing: the person signed in, else — a job, a command — the account's owner. */
    private function person(Account $account): ?User
    {
        $user = $this->security?->getUser();

        return $user instanceof User ? $user : $account->usr;
    }

    private function sendingAddress(Account $account, ?string $address): ?string
    {
        $email = AddressHelper::email($address);

        return '' !== $email ? $email : ($account->displayAddress ?? $account->email);
    }

    private function memberSignature(Account $account): ?string
    {
        $user = $this->security?->getUser();

        if (null === $this->shared || false === $user instanceof User || $account->usr === $user) {
            return null;
        }

        return $this->orNull($this->shared->of($user, $account)->signature);
    }

    private function aliasFor(Account $account, ?string $address): ?EmailAlias
    {
        $wanted = AddressHelper::email($address);

        if ('' === $wanted) {
            return null;
        }

        foreach ($account->aliases as $alias) {
            if (AddressHelper::email($alias->address) === $wanted) {
                return $alias;
            }
        }

        return null;
    }

    private function orNull(mixed $stored): ?string
    {
        if (false === is_string($stored) || '' === trim($stored)) {
            return null;
        }

        return $stored;
    }
}
