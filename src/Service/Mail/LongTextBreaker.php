<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Dom\HTMLDocument;
use Dom\Text;
use Dom\XPath;

/**
 * Gives a long address in a printed mail places to wrap.
 *
 * On paper a table column has to keep its words whole, and a table too wide
 * for the sheet is cut off, because browsers only scale a page down so far. CSS
 * cannot have both: it either breaks "Commit" in a narrow column or lets a
 * 200-character reset link in a layout table run off the paper. Telling a word
 * from an address takes its length, so it is done here, with a `<wbr>` every
 * few characters of a run too long to be a word. Nothing visible is added.
 *
 * Print only. The reading frame scrolls sideways instead.
 */
final readonly class LongTextBreaker
{
    /**
     * Forty unspaced characters is an address or a token, not a word. ASCII
     * only: Japanese or Chinese has no spaces either, and the browser already
     * knows where those lines may break.
     */
    private const string LONG_RUN = '/[\x21-\x7E]{40,}/';

    private const int PIECE = 10;

    /** @param string $html sanitised body HTML (a fragment) */
    public function apply(string $html): string
    {
        // Most mails have no such run, and are then printed exactly as stored.
        // Tags count as text here, which only costs a needless parse.
        if (1 !== preg_match(self::LONG_RUN, $html)) {
            return $html;
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $body     = $document->body;

        if (null === $body) {
            return $html;
        }

        foreach (iterator_to_array(new XPath($document)->query('.//text()', $body), false) as $text) {
            if ($text instanceof Text) {
                $this->split($document, $text);
            }
        }

        return $body->innerHTML;
    }

    private function split(HTMLDocument $document, Text $text): void
    {
        if (false === (bool) preg_match_all(self::LONG_RUN, $text->data, $runs, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $pieces = [];
        $from   = 0;

        foreach ($runs[0] as [$run, $offset]) {
            $parts    = str_split($run, self::PIECE);
            $pieces[] = substr($text->data, $from, $offset - $from) . array_shift($parts);
            array_push($pieces, ...$parts);
            $from = $offset + strlen($run);
        }

        $pieces[array_key_last($pieces)] .= substr($text->data, $from);

        $nodes = [];

        foreach ($pieces as $index => $piece) {
            if (0 < $index) {
                $nodes[] = $document->createElement('wbr');
            }

            $nodes[] = $document->createTextNode($piece);
        }

        $text->replaceWith(...$nodes);
    }
}
