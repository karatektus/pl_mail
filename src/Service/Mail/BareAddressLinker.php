<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Service\Task\TextLinkifier;

/**
 * Makes the web addresses an HTML mail only wrote out clickable.
 *
 * Plenty of senders put "Unsubscribe (https://…)" in an HTML body with no `<a>`
 * around it. A display transformation like QuoteCollapser: done on the way to the
 * frame, so stored mail gets it too and `bodyHtmlSafe` stays what was sent.
 *
 * What counts as an address is TextLinkifier's to say. The link's text is always
 * the address it opens, so it cannot claim to lead somewhere else.
 */
final readonly class BareAddressLinker
{
    /** Already a link, a control, or text nobody reads as prose. */
    private const string LEFT_ALONE = 'a, button, select, textarea, script, style, title';

    /** Elements that can split a word without breaking the line. */
    private const array INLINE = ['b', 'em', 'font', 'i', 'mark', 's', 'small', 'span', 'strong', 'u', 'wbr'];

    public function __construct(
        private TextLinkifier $addresses,
    ) {
    }

    /** @param string $html already-sanitized body HTML (a fragment) */
    public function link(string $html): string
    {
        if (1 !== preg_match('~https?://|www\.~i', $html)) {
            return $html;
        }

        try {
            $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        } catch (\Throwable) {
            return $html;
        }

        $body = $document->body;

        if (null === $body) {
            return $html;
        }

        $linked = false;

        foreach (iterator_to_array(new \Dom\XPath($document)->query('.//text()', $body), false) as $node) {
            if (true === $node instanceof \Dom\Text && true === $this->linkIn($document, $node)) {
                $linked = true;
            }
        }

        return true === $linked ? $body->innerHTML : $html;
    }

    private function linkIn(\Dom\HTMLDocument $document, \Dom\Text $node): bool
    {
        $text      = $node->data;
        $addresses = $this->addresses->addresses($text);

        if ([] === $addresses || null !== $node->parentElement?->closest(self::LEFT_ALONE)) {
            return false;
        }

        $last = $addresses[array_key_last($addresses)];

        if (strlen($text) === $last['offset'] + strlen($last['text']) && true === $this->continuesAfter($node)) {
            array_pop($addresses);
        }

        if ([] === $addresses) {
            return false;
        }

        $pieces = $document->createDocumentFragment();
        $offset = 0;

        foreach ($addresses as ['text' => $address, 'href' => $href, 'offset' => $start]) {
            $anchor = $document->createElement('a');
            $anchor->setAttribute('href', $href);
            $anchor->setAttribute('target', '_blank');
            $anchor->setAttribute('rel', 'noopener noreferrer');
            $anchor->textContent = $address;

            $pieces->append(substr($text, $offset, $start - $offset), $anchor);

            $offset = $start + strlen($address);
        }

        $pieces->append(substr($text, $offset));
        $node->replaceWith($pieces);

        return true;
    }

    /**
     * Whether the address runs on in the next element, as in
     * `https://example.org/<wbr>path`. Half an address is a link to the wrong
     * page, so that one stays text.
     */
    private function continuesAfter(\Dom\Node $node): bool
    {
        while (true) {
            while (null === $node->nextSibling) {
                $node = $node->parentNode;

                if (null === $node || false === $this->isInline($node)) {
                    return false;
                }
            }

            $node = $node->nextSibling;

            if (false === $node instanceof \Dom\Text && false === $this->isInline($node)) {
                return false;
            }

            $text = (string) $node->textContent;

            if ('' !== $text) {
                return 1 === preg_match('~^[\pL\pN/_%=&?#+-]~u', $text);
            }
        }
    }

    private function isInline(\Dom\Node $node): bool
    {
        return true === $node instanceof \Dom\Element
            && true === in_array(strtolower($node->localName), self::INLINE, true);
    }
}
