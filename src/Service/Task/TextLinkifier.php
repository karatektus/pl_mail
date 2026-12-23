<?php

declare(strict_types=1);

namespace App\Service\Task;

/**
 * Turns the addresses in plain text into links, and escapes everything else.
 *
 * The text is somebody's own, or arrived from a CalDAV server or another client,
 * so it is treated like mail: nothing in it is markup. Tokenised and escaped
 * piece by piece rather than escaped first and searched afterwards, because a
 * search over escaped text finds `&amp;` inside a query string and cuts the
 * address there, and a replace over the original would have to trust it.
 *
 * Only http, https and a bare `www.`, so `javascript:` is never a candidate: the
 * pattern has to name a scheme to find one, and it names two. Those are also the
 * prefixes GitHub's autolinks go by; `example.org` on its own stays text, because
 * so would have to `report.md` and a full stop with no space after it.
 *
 * Mail uses the same rules: plain-text bodies through linkify(), HTML ones
 * through App\Service\Mail\BareAddressLinker, which works on addresses().
 */
final class TextLinkifier
{
    private const string ADDRESS = '~(?:\bhttps?://(?=[\pL\pN\[])|(?<![\w.@/-])www\.(?=[\pL\pN]))[^\s<>"\'' . self::ENDS . ']+~iu';

    /**
     * What no address holds unencoded, so it ends there: typographic quotes, an
     * ellipsis, the full-width punctuation Chinese and Japanese put straight
     * after an address with no space, and the invisible characters that would
     * let a link read differently from where it goes.
     */
    private const string ENDS = '“”„‘’«»…。、，．；：！？（）「」『』【】《》\x{200B}\x{202A}-\x{202E}\x{2066}-\x{2069}';

    /** What ends a sentence after an address and is not part of it. */
    private const string TRAILING = '.,;:!?*';

    public function linkify(?string $text): string
    {
        if (null === $text || '' === $text) {
            return '';
        }

        $html   = '';
        $offset = 0;

        foreach ($this->addresses($text) as ['text' => $address, 'href' => $href, 'offset' => $start]) {
            $html .= $this->escape(substr($text, $offset, $start - $offset));
            $html .= sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" class="text-accent underline">%s</a>',
                $this->escape($href),
                $this->escape($address),
            );

            $offset = $start + strlen($address);
        }

        return $html . $this->escape(substr($text, $offset));
    }

    /**
     * The addresses in a text, in order. Nothing is escaped, offsets are bytes.
     *
     * @return list<array{text: string, href: string, offset: int}>
     */
    public function addresses(string $text): array
    {
        if (false === preg_match_all(self::ADDRESS, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $addresses = [];

        foreach ($matches[0] as [$address, $start]) {
            $trimmed     = $this->withoutTrailing($address);
            $addresses[] = ['text' => $trimmed, 'href' => $this->href($trimmed), 'offset' => $start];
        }

        return $addresses;
    }

    private function href(string $address): string
    {
        return 0 === stripos($address, 'www.') ? 'https://' . $address : $address;
    }

    /**
     * Sentence punctuation comes off the end, and so does a closing bracket with
     * no opening one in the address — "(see https://example.org)" — while
     * Wikipedia's "Foo_(bar)" keeps its own.
     */
    private function withoutTrailing(string $address): string
    {
        // Counted once, not again for every bracket taken off: a stranger's mail
        // can end an address in a hundred thousand of them.
        $unopened = [];

        foreach ([')' => '(', ']' => '[', '}' => '{'] as $closing => $opening) {
            $unopened[$closing] = substr_count($address, $closing) - substr_count($address, $opening);
        }

        for ($end = strlen($address); $end > 0; --$end) {
            $last = $address[$end - 1];

            if (0 < ($unopened[$last] ?? 0)) {
                --$unopened[$last];
            } elseif (false === str_contains(self::TRAILING, $last)) {
                break;
            }
        }

        return substr($address, 0, $end);
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
