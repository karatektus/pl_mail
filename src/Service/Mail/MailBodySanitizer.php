<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Helper\CharsetHelper;
use App\Entity\Mail\Message;
use Dom\HTMLDocument;
use Psr\Log\LoggerInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Produces the render-ready, isolated HTML stored on Message::bodyHtmlSafe.
 *
 * Runs once at ingest (both syncers), AFTER the message and its MessageParts
 * have been flushed — inline `cid:` refs need the parts' IDs to resolve.
 *
 * The pipeline mirrors how Gmail renders mail inline in its own DOM rather than
 * in an iframe:
 *   1. Re-tag the document's own charset declaration, which the ingest
 *      conversion invalidated and both parsers below would otherwise obey.
 *   2. Resolve `cid:` references (img src + url() in CSS) to our lazy
 *      attachment route.
 *   3. Flatten <style> blocks onto elements as inline styles — the inline
 *      styles become the sole carrier of the email's visual design. On a tree
 *      the HTML5 parser built: see Html5CssInliner for what the library's own
 *      parser did to a link wrapped around a table.
 *   4. Sanitize: drop scripts / forms / iframes / <style> / classes, force
 *      links to open away from the app, keep the inline styles.
 */
final readonly class MailBodySanitizer
{
    /**
     * Symfony's HtmlSanitizer truncates input past this length. The default is
     * 20 KB, which most real emails exceed — set generously (Gmail itself clips
     * around 102 KB).
     */
    private const int MAX_INPUT_LENGTH = 2_000_000;

    /**
     * Elements the allow-list need not name for containsElementOutside() to
     * call a body unaffected.
     *
     * The void elements have no content, so dropping one and unwrapping it
     * come out the same; `<meta>` alone is in nearly every mail and would
     * otherwise make the check say yes to all of them. `html`, `head` and
     * `body` never reach the sanitizer as elements: it parses the input as
     * the content of a `<body>`, where the parser ignores those three tags.
     */
    private const array CONTENTLESS_ELEMENTS = [
        'area', 'base', 'basefont', 'bgsound', 'br', 'col', 'embed', 'frame', 'hr', 'image', 'img',
        'input', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr',
        'html', 'head', 'body',
    ];

    /**
     * The attributes a body composed in plMail is allowed to keep, on top of
     * the inbound-mail allow-list.
     *
     * A closed list rather than "any data-*": the point is that the set is
     * known and inert, and a wildcard would readmit whatever a future editor
     * feature — or a paste — happens to write.
     */
    private const array COMPOSE_MARKERS = [
        'data-quoted',
        'data-quote-wrapped',
        'data-quote-toggle',
        'data-pl-signature',
        // A quote the writer made, as opposed to the message being answered.
        'data-pl-quote',
        'data-cid',
        // Templates. `data-pl-signature-pinned` marks a signature a template
        // chose by name, which a change of From must leave alone;
        // `data-pl-var` marks a recipient variable still waiting for a
        // recipient. Without them a draft saved between inserting a template
        // and addressing it would come back with the placeholder as ordinary
        // text: never filled in, and never warned about on Send.
        'data-pl-signature-pinned',
        'data-pl-var',
        // Where the composer puts an encrypted original it decrypted in the
        // browser (ReplyDraftBuilder::quote()). A message id, nothing more;
        // planted by hand it fetches a raw source the person owns anyway.
        'data-quote-sealed',
        // A picture's crop, turn and file size (#515), as fractions, a number
        // of degrees and a preset name: the recipe the composer makes the
        // picture's bytes from, again from the original each time, so a draft
        // opened tomorrow can still widen a crop, undo a turn or go back to
        // Full size. The width it is shown at is the ordinary `width`
        // attribute, which the allow-list already keeps.
        'data-pl-crop',
        'data-pl-rotate',
        'data-pl-size',
    ];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface       $logger,
    )
    {
    }

    public function sanitize(Message $message): void
    {
        $html = $message->bodyHtml;

        if (null === $html || '' === trim($html)) {
            $message->bodyHtmlSafe = null;

            return;
        }

        // First, before anything parses it. bodyHtml is UTF-8 — the MIME layer
        // saw to that — but the sender's own `<meta charset=iso-8859-1>` came
        // through the conversion unchanged and now contradicts the bytes.
        // Symfony's sanitizer parses with Dom\HTMLDocument, which follows the
        // HTML encoding sniffing algorithm and believes that tag over any
        // default: "über" came back out as "Ã¼ber". Correcting the declaration
        // is what the specification asks of anything that transcodes a
        // document, and it is the same argument as CharsetHelper's bytes over
        // labels, one layer further down.
        $html = CharsetHelper::retagHtmlAsUtf8($html);
        $html = $this->resolveCids($html, $message);
        $html = $this->inlineStyles($html);
        // A draft keeps the composer's markers (pl_mail_android#33). Its body
        // was composed here — it went through sanitizeComposedBody() on its way
        // in — and this is the copy JMAP serves: without data-quoted and
        // data-pl-signature an app reopening the draft cannot tell the
        // person's own writing from the quote and the signature under it, and
        // loads all three into its editor. The markers are inert; see
        // sanitizeComposedBody().
        $sanitizer = true === $message->hasFlag(MessageFlag::DRAFT)
            ? $this->buildComposeSanitizer()
            // Width-responsive layout rules, kept for the browser to apply at
            // the frame widths they ask for: see WideScreenRules and
            // WideScreenLayout. Only on the copy that is shown, not in a quote
            // that is sent on.
            : new HtmlSanitizer(
                $this->allowList()
                    ->allowAttribute(WideScreenRules::ATTRIBUTE, '*')
                    ->allowAttribute(WideScreenRules::NARROW_ATTRIBUTE, '*'),
            );

        $html = $sanitizer->sanitize(self::withoutStyleSheets($html));

        $message->bodyHtmlSafe = $html;
    }

    /**
     * The same sanitiser, over a fragment that belongs to no Message.
     *
     * Exists for the signature: it is HTML the user composes in a
     * contenteditable and the server then injects into every message they
     * send, so it is untrusted input twice over — once when it is written
     * (paste carries whatever the clipboard held) and once when it is read
     * back out of jsonb, which anything with database access can have edited.
     * Running it through the same allow-list as inbound mail means a signature
     * cannot carry a script, a form or an iframe into the composer.
     *
     * No cid resolution and no CSS inlining: a fragment has no message to
     * resolve `cid:` against, and the editor already writes inline styles.
     *
     * Note that the allow-list drops `class` and every `data-` attribute, so a
     * sanitised signature can never carry the `data-pl-signature` marker or a
     * `data-cid` of its own — the wrapper is added around the result, and
     * InlineImageRewriter therefore never sees an image inside a signature as
     * one of its own.
     */
    public function sanitizeFragment(?string $html): string
    {
        if (null === $html || '' === trim($html)) {
            return '';
        }

        return trim($this->buildSanitizer()->sanitize(self::withoutStyleSheets(CharsetHelper::retagHtmlAsUtf8($html))));
    }

    /**
     * A received mail's body, on its way into the quote under a reply or a
     * forward.
     *
     * sanitizeFragment() with one difference: `cid:` images keep their src.
     * The quote used to go through sanitizeFragment() itself, whose allow-list
     * has no `cid:` scheme, so every embedded image arrived in the draft as an
     * `<img>` with no src at all — not even a broken icon, just nothing where
     * the screenshot was, in the window and for the recipient (#1206). Kept, the
     * reference is what ForwardedAttachments::embed() pairs with the copy of
     * the part it names; a `cid:` it could not copy shows as a broken image,
     * which at least says something was there.
     *
     * Still the mail allow-list and not the compose one: the compose markers
     * (`data-quoted`, `data-pl-signature`, …) are the composer's own, and a
     * stranger's mail must not arrive carrying them. The `cid:` references are
     * restored as sanitizeComposedBody() restores them, for the same reason.
     */
    public function sanitizeQuotedBody(?string $html): string
    {
        if (null === $html || '' === trim($html)) {
            return '';
        }

        $sanitizer = new HtmlSanitizer($this->allowList()->allowMediaSchemes(['https', 'http', 'data', 'cid']));

        return trim($this->restoreCidReferences(
            $sanitizer->sanitize(self::withoutStyleSheets(CharsetHelper::retagHtmlAsUtf8($html))),
        ));
    }

    /**
     * A body the user composed here, on its way into the database.
     *
     * The same allow-list as inbound mail, because a composed body contains
     * inbound mail: the quote under a reply is the sender's HTML, and until
     * this method existed it went into `bodyHtml` raw, was echoed into the
     * app's own document by the compose window's `|raw`, and ran there. That
     * is the path a reply to a hostile mail took — the read path was sandboxed,
     * the answer path was not.
     *
     * What it adds is the attributes the composer writes itself — the list is
     * COMPOSE_MARKERS. The mail allow-list drops every `data-` attribute, which is right for a stranger's
     * HTML and wrong here: `data-quoted` is how the quote is found — to collapse
     * it, to cut it off the snippet, to tell the user's own writing from the
     * mail they are answering — `data-cid` is the whole bridge between an
     * inline image in the editor and the `cid:` reference that goes on the wire
     * (InlineImageRewriter), and `data-pl-signature` is what a changed From
     * replaces. Sanitising without them would leave the body safe and the
     * features broken: quotes that no longer collapse, snippets containing the
     * whole quoted thread, inline images that arrive as strangers.
     *
     * They are safe to keep because they are inert. None is a URL, none is
     * script, and nothing reads them as anything but a marker to find a node
     * by; an attacker who plants `data-quoted` on their own mail has achieved
     * a collapsed quote.
     *
     * `class` is deliberately NOT among them, even though SignatureProvider
     * writes `class="pl-signature"` beside the marker: nothing styles or
     * queries that class — the attribute is the handle everywhere — and
     * allowing class through would let pasted markup collide with the app's own
     * CSS in a document that, unlike the reading frame, is shared with it.
     */
    public function sanitizeComposedBody(?string $html): string
    {
        if (null === $html || '' === trim($html)) {
            return '';
        }

        return trim($this->restoreCidReferences(
            $this->buildComposeSanitizer()->sanitize(self::withoutStyleSheets($this->unfoldQuotes(CharsetHelper::retagHtmlAsUtf8($html)))),
        ));
    }

    /**
     * Take the composer's "show quoted text" fold back out of a body.
     *
     * The compose window folds the quote under a reply: it wraps it in
     * `[data-quote-wrapped]` beside a `[data-quote-toggle]` button and hides
     * it with an inline `display: none`. That is editor state, like the
     * cursor, and none of it belongs in the mail. The editor's own clean-up
     * dropped the button and kept the rest, so every reply sent with the quote
     * still folded — which is how the composer opens — went out with its
     * history invisible to the recipient, in every client (#257).
     *
     * The editor no longer sends it either; this is the copy that holds for a
     * compose page loaded before that fix, and for any other client that
     * posts a body. Drafts lose the fold too, which costs nothing: the
     * composer folds the quote again every time it opens one.
     *
     * Before sanitising rather than after, so the body is parsed and
     * serialised by the sanitiser once more and comes out in its usual shape.
     */
    private function unfoldQuotes(string $html): string
    {
        if (false === str_contains($html, 'data-quote-wrapped')) {
            return $html;
        }

        try {
            $document = \Dom\HTMLDocument::createFromString(
                '<!DOCTYPE html><html><body>' . $html . '</body></html>',
                LIBXML_NOERROR,
                'UTF-8',
            );
        } catch (\Throwable) {
            return $html;
        }

        $body = $document->body;

        if (null === $body) {
            return $html;
        }

        // The chip holding it and the remove button beside it (#1210) are the
        // same editor state.
        foreach ($body->querySelectorAll('[data-quote-chip], [data-quote-toggle], [data-quote-remove]') as $toggle) {
            $toggle->remove();
        }

        foreach ($body->querySelectorAll('[data-quote-wrapped]') as $wrapper) {
            $parent = $wrapper->parentNode;

            if (null === $parent) {
                continue;
            }

            foreach (iterator_to_array($wrapper->childNodes) as $child) {
                if ($child instanceof \Dom\Element && $child->hasAttribute('style')) {
                    $style = trim((string) preg_replace(
                        '/(^|;)\s*display\s*:\s*none\s*(!important\s*)?(?=;|$)/i',
                        '$1',
                        (string) $child->getAttribute('style'),
                    ), " ;\t\n");

                    if ('' === $style) {
                        $child->removeAttribute('style');
                    } else {
                        $child->setAttribute('style', $style);
                    }
                }

                $parent->insertBefore($child, $wrapper);
            }

            $wrapper->remove();
        }

        return $body->innerHTML;
    }

    /**
     * Put `cid:` references back the way the wire needs them.
     *
     * The sanitiser escapes `@` to `&#64;` in every attribute value, which is
     * correct HTML and correct in a browser — and fatal here, because a `cid:`
     * reference is matched as a literal string twice on the way out. Symfony's
     * Email::prepareParts() pairs an embedded part to the body by searching for
     * `cid:<name>` and replacing it; InlineAttachmentDetector decides at ingest
     * whether a part is an inline body asset by the same kind of match. Neither
     * parses HTML, so `cid:logo&#64;plmail` pairs with nothing: the image is
     * embedded with a Content-ID the body never mentions, and every mail sent
     * with an inline image goes out with a broken one.
     *
     * Only inside `cid:`, and only when the decoded reference still looks like
     * a reference. Decoding an attribute value in general would be a way back
     * out of it — `&quot;` becoming a quote that ends the attribute early is
     * the whole reason the sanitiser encodes in the first place — so anything
     * that decodes to a quote, an angle bracket, whitespace or another
     * ampersand is left exactly as the sanitiser wrote it.
     */
    private function restoreCidReferences(string $html): string
    {
        if (false === str_contains($html, 'cid:')) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/cid:[^"\'\s>)]+/i',
            static function (array $m): string {
                $decoded = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return 1 === preg_match('/^cid:[^"\'<>\s&]+$/', $decoded) ? $decoded : $m[0];
            },
            $html,
        );
    }

    /**
     * Rewrite every `cid:` reference — img src and url(...) inside CSS — to the
     * lazy attachment route. Absolute-PATH (not URL) so no request/host context
     * is needed inside the worker.
     */
    private function resolveCids(string $html, Message $message): string
    {
        $map = [];

        foreach ($message->messageParts as $part) {
            $cid = $part->contentId;

            if (null === $cid || '' === $cid) {
                continue;
            }

            $map[strtolower($cid)] = $this->urlGenerator->generate(
                'app_mail_attachment',
                ['id' => $part->id],
                UrlGeneratorInterface::ABSOLUTE_PATH,
            );
        }

        if (count($map) === 0) {
            return $html;
        }

        return (string)preg_replace_callback(
            '/cid:([^"\'\)\s>]+)/i',
            static function (array $m) use ($map): string {
                $cid = strtolower(trim($m[1]));

                return $map[$cid] ?? ('cid:' . $m[1]);
            },
            $html,
        );
    }

    private function inlineStyles(string $html): string
    {
        // CssToInlineStyles converts each selector to XPath and runs it. An exotic
        // or malformed selector yields invalid XPath, which DOMXPath emits as a
        // warning — and Symfony's handler promotes that to an exception, aborting
        // inlining for the entire message. Swallow warnings for the duration so the
        // library skips only the offending selector; genuine failures still fall
        // through to the catch and sanitize the raw body.
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            return new Html5CssInliner()->convert($html);
        } catch (\Throwable $e) {
            $this->logger->warning('MailBodySanitizer: CSS inlining failed, sanitizing raw body', [
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            return $html;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Every element name the allow-list has an answer for (allow, unwrap or
     * drop), plus the ones without content: what containsElementOutside()
     * measures a body against.
     *
     * Read from the configuration itself rather than kept as a second list,
     * so the two cannot drift apart. Asked for once per walk by its caller:
     * this class is readonly and cannot keep it, and building the
     * configuration clones it once per element.
     *
     * @return array<string, true>
     */
    public function knownElements(): array
    {
        $config = $this->allowList();
        $known  = array_fill_keys(self::CONTENTLESS_ELEMENTS, true);

        foreach ([$config->getAllowedElements(), $config->getBlockedElements(), $config->getDroppedElements()] as $elements) {
            foreach (array_keys($elements) as $element) {
                $known[strtolower($element)] = true;
            }
        }

        return $known;
    }

    /**
     * Whether the raw body has a tag the allow-list does not name — the mail
     * an earlier sanitizer dropped content from, before unknown elements were
     * unwrapped (#719).
     *
     * A look at the tag names, not a parse: it runs over every stored HTML
     * body during the repair, and nearly all of them say no. It errs towards
     * yes — a tag inside a comment, such as Outlook's `<v:roundrect>` in an
     * `[if mso]` block, counts too — which costs a sanitise that changes
     * nothing, never a body left blank.
     *
     * @param array<string, true> $known from knownElements()
     */
    public static function containsElementOutside(string $html, array $known): bool
    {
        if (0 === preg_match_all('/<([a-z][^\s\/>]*)/i', $html, $matches)) {
            return false;
        }

        foreach ($matches[1] as $name) {
            if (!isset($known[strtolower($name)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Take out every `<style>` and `<title>` before the sanitizer sees them.
     *
     * Symfony ignores dropElement() for an element it counts as a `<head>`
     * element when it sanitizes a body, and hands it to the default action
     * instead. With unknown elements unwrapped (see allowList()) that action
     * keeps their content, and a stylesheet in the body would be shown as
     * text. A stylesheet is already on the elements by now, and a title is
     * never part of the letter.
     */
    private static function withoutStyleSheets(string $html): string
    {
        if (1 !== preg_match('/<(?:style|title)\b/i', $html)) {
            return $html;
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        foreach (iterator_to_array($document->querySelectorAll('style, title')) as $element) {
            $element->remove();
        }

        return $document->saveHtml();
    }

    private function buildSanitizer(): HtmlSanitizer
    {
        return new HtmlSanitizer($this->allowList());
    }

    /**
     * The allow-list plus the composer's own markers. See
     * sanitizeComposedBody() for why each one is on the list.
     */
    private function buildComposeSanitizer(): HtmlSanitizer
    {
        $config = $this->allowList();

        foreach (self::COMPOSE_MARKERS as $marker) {
            // Reassigned, not called for effect: HtmlSanitizerConfig is
            // immutable and every allow* method answers a clone. A bare
            // $config->allowAttribute(...) configures a copy that is then
            // dropped, which looks exactly like a working allow-list and
            // silently strips everything it was supposed to keep.
            $config = $config->allowAttribute($marker, '*');
        }

        // A composed body is shown in the app's own document, not in a frame,
        // so the stricter half applies: see EscapingStyleAttributeSanitizer.
        $config = $config->withAttributeSanitizer(new EscapingStyleAttributeSanitizer(composing: true));

        // `cid:` on top of the mail schemes, because of WHERE this runs.
        // DraftPersister::save() rewrites the editor's attachment URLs into
        // `cid:` references BEFORE the draft is persisted — the stored body is
        // the one that goes on the wire — so by the time a composed body
        // reaches this sanitiser its inline images already point at cid.
        // Without the scheme they are stripped to src-less <img> tags and every
        // inline image a user attaches disappears on the next autosave.
        return new HtmlSanitizer($config->allowMediaSchemes(['https', 'http', 'data', 'cid']));
    }

    private function allowList(): HtmlSanitizerConfig
    {
        $config = new HtmlSanitizerConfig()
            // Structurally-safe baseline (text, lists, tables, …).
            ->allowSafeElements()
            // An element the list does not name is unwrapped, not dropped.
            // Symfony drops it by default, children and all, and Nayax wraps
            // every mail it sends in a `<message>` element: the whole letter
            // went and the body showed blank. What must never be read is
            // dropped by name below instead.
            ->defaultAction(HtmlSanitizerAction::Block)
            // Drop these entirely — content included — so nothing leaks as text.
            // <style> is redundant after inlining; the rest are never wanted.
            ->dropElement('head')
            ->dropElement('title')
            ->dropElement('style')
            ->dropElement('script')
            ->dropElement('iframe')
            ->dropElement('object')
            ->dropElement('embed')
            // Content that is never shown: Outlook's settings block, inert
            // templates, and the fallbacks for clients without scripts,
            // plugins or frames. Unwrapped, they would read as stray text.
            ->dropElement('xml')
            ->dropElement('template')
            ->dropElement('noscript')
            ->dropElement('noembed')
            ->dropElement('noframes')
            // A form is unwrapped, not dropped. Review requests put the whole
            // product card inside one — photo, name, star links — and dropping
            // the element took all of it with it (#271). The two controls whose
            // content is a field value rather than prose go with their content,
            // or a prefilled textarea would read as part of the letter. `input`
            // is not on the safe list and has no content to keep.
            ->blockElement('form')
            ->dropElement('textarea')
            ->dropElement('select')
            // Images: our resolved attachment route + remote/data sources.
            ->allowElement('img', ['src', 'alt', 'title', 'width', 'height', 'style'])
            // Links, forced to open away from the app.
            ->allowElement('a', ['href', 'title', 'style'])
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            // Presentational table attributes emails still lean on.
            ->allowAttribute('bgcolor', '*')
            ->allowAttribute('align', '*')
            ->allowAttribute('valign', '*')
            ->allowAttribute('width', '*')
            ->allowAttribute('height', '*')
            // The inlined styles ARE the visual design — must survive on every
            // element the inliner touched (td, span, div, p, …). Deliberately
            // NOT allowing class/id: stripping them is Gmail-faithful and avoids
            // email selectors colliding with the app's own CSS in the shared DOM.
            ->allowAttribute('style', '*')
            // URL policy. http stays allowed; upgrading/proxying remote images
            // is a render-time concern (image proxy), not an ingest one.
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['https', 'http', 'data'])
            ->allowRelativeMedias()
            // ...but only the relative URL resolveCids() writes. Any other one
            // resolves against plMail wherever the body is shown — the print
            // view puts it straight into an app page — and becomes a request,
            // with the reader's session, somewhere the sender chose.
            ->withAttributeSanitizer(new RelativeUrlAttributeSanitizer())
            // Styles stay, but not the ones that take an element out of the
            // message and onto the page around it.
            ->withAttributeSanitizer(new EscapingStyleAttributeSanitizer())
            ->withMaxInputLength(self::MAX_INPUT_LENGTH);

        return $config;
    }
}
