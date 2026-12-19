<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The compose-time inverse of MailBodySanitizer::resolveCids().
 *
 * An inline image lives twice. In the browser it has to be a URL the editor
 * can actually render — the attachment route — because a contenteditable
 * showing `src="cid:…"` shows a broken icon. On the wire it has to be
 * `cid:…`, because that is the only reference a receiving mail client can
 * resolve against the embedded part; a mail carrying a link back into plMail
 * renders as a broken image for everyone who is not logged in to it, which is
 * everyone.
 *
 * The bridge between the two is `data-cid`, written by the compose controller
 * next to the src. It is the identity of the part, so neither direction has to
 * parse a URL or trust that the route shape never changes:
 *
 *   editor / display   <img src="/mail/attachment/12" data-cid="a@plmail">
 *   stored / outbound  <img src="cid:a@plmail"        data-cid="a@plmail">
 *
 * toCid() runs inside DraftPersister::save(), so an autosave and a send store
 * the same body and plainTextBody() sees the same HTML. toDisplay() runs when
 * a draft is rendered back into the compose window.
 */
final readonly class InlineImageRewriter
{
    /**
     * Every <img> tag, captured whole so the attributes can be rewritten
     * without a parser and without touching anything else in the body.
     */
    private const string IMG = '/<img\b[^>]*>/i';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Point every inline image at its `cid:` reference — what goes on the wire.
     *
     * Driven by `data-cid` alone: an <img> without one is a remote or pasted
     * image the user put there themselves and is left exactly as it is.
     */
    public function toCid(?string $html): ?string
    {
        return $this->rewriteImages($html, function (string $tag, string $cid): string {
            return $this->withSrc($tag, 'cid:' . $cid);
        });
    }

    /**
     * Point every inline image back at the attachment route — what the editor
     * and the draft preview can render.
     *
     * Absolute path rather than URL, like resolveCids(): no request or host
     * context is needed, and the body is rendered inside this app either way.
     */
    public function toDisplay(?string $html, Message $message): ?string
    {
        $urls = $this->urlsByContentId($message);

        if ([] === $urls) {
            return $html;
        }

        return $this->rewriteImages($html, function (string $tag, string $cid) use ($urls): string {
            $url = $urls[strtolower($cid)] ?? null;

            // The part is gone — leave the tag alone rather than inventing a
            // route to a row that no longer exists.
            return null === $url ? $tag : $this->withSrc($tag, $url);
        });
    }

    /**
     * Mark the `cid:` images of a quoted original as the draft's own.
     *
     * A forward or a reply quotes the original through the mail allow-list,
     * which drops every `data-` attribute, so what arrives in the draft is a
     * bare `<img src="cid:…">`. Once ForwardedAttachments has copied the part
     * that reference names, this adds the `data-cid` the rest of the class is
     * driven by — without it toDisplay() passes the tag by and the editor shows
     * a broken image for a picture the draft holds.
     *
     * Only the images named in $contentIds: a `cid:` whose part was not copied
     * (over the size limit, unreadable) stays unmarked rather than claiming a
     * part the draft does not have.
     *
     * @param list<string> $contentIds the content ids of the parts copied
     */
    public function markEmbedded(?string $html, array $contentIds): ?string
    {
        if (null === $html || '' === $html || [] === $contentIds) {
            return $html;
        }

        $byLowercase = [];

        foreach ($contentIds as $contentId) {
            $byLowercase[strtolower($contentId)] = $contentId;
        }

        return (string) preg_replace_callback(
            self::IMG,
            static function (array $m) use ($byLowercase): string {
                $tag = $m[0];

                if (1 === preg_match('/\bdata-cid\s*=/i', $tag)) {
                    return $tag;
                }

                $reference = self::cidSourceOf($tag);

                if (null === $reference) {
                    return $tag;
                }

                $contentId = $byLowercase[strtolower($reference)] ?? null;

                if (null === $contentId) {
                    return $tag;
                }

                $escaped = htmlspecialchars($contentId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                return (string) preg_replace('/^<img\b/i', '<img data-cid="' . $escaped . '"', $tag, 1);
            },
            $html,
        );
    }

    /**
     * The content ids the body's `<img>` tags show by `cid:`, lowercased.
     *
     * Images only, and that is the point of asking here rather than
     * InlineAttachmentDetector, which matches a `cid:` anywhere — a CSS
     * `url(cid:…)` background included. Symfony's Email::prepareParts() pairs
     * a part with the body only through `<img src="cid:…">` or a `background=`
     * attribute, which the mail allow-list does not keep; a part it cannot
     * pair is sent as an ordinary attachment. Copied for a CSS background, the
     * picture would reach the recipient as a file the mail never shows.
     *
     * @return list<string>
     */
    public function imageContentIds(?string $html): array
    {
        if (null === $html || false === stripos($html, 'cid:')) {
            return [];
        }

        preg_match_all(self::IMG, $html, $tags);

        $contentIds = [];

        foreach ($tags[0] as $tag) {
            $reference = self::cidSourceOf($tag);

            if (null !== $reference) {
                $contentIds[strtolower($reference)] = true;
            }
        }

        return array_keys($contentIds);
    }

    /**
     * @param callable(string, string): string $rewrite tag and content id in,
     *                                                  replacement tag out
     */
    private function rewriteImages(?string $html, callable $rewrite): ?string
    {
        if (null === $html || '' === $html) {
            return $html;
        }

        if (false === str_contains($html, 'data-cid')) {
            return $html;
        }

        return (string) preg_replace_callback(
            self::IMG,
            static function (array $m) use ($rewrite): string {
                $tag = $m[0];

                if (1 !== preg_match('/\bdata-cid\s*=\s*(["\'])(.*?)\1/i', $tag, $attr)) {
                    return $tag;
                }

                $cid = html_entity_decode($attr[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return '' === $cid ? $tag : $rewrite($tag, $cid);
            },
            $html,
        );
    }

    /** Replace the tag's src, or add one to a tag that somehow lost it. */
    private function withSrc(string $tag, string $src): string
    {
        $escaped = htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $rewritten = preg_replace(
            '/\bsrc\s*=\s*(["\']).*?\1/i',
            'src="' . $escaped . '"',
            $tag,
            1,
            $count,
        );

        if (null !== $rewritten && $count > 0) {
            return $rewritten;
        }

        return (string) preg_replace('/^<img\b/i', '<img src="' . $escaped . '"', $tag, 1);
    }

    /**
     * @return array<string, string> lowercased content id → attachment path
     */
    private function urlsByContentId(Message $message): array
    {
        $urls = [];

        foreach ($message->messageParts as $part) {
            $cid = $part->contentId;

            if (null === $cid || '' === $cid || null === $part->id) {
                continue;
            }

            $urls[strtolower($cid)] = $this->urlGenerator->generate(
                'app_mail_attachment',
                ['id' => $part->id],
                UrlGeneratorInterface::ABSOLUTE_PATH,
            );
        }

        return $urls;
    }

    /**
     * The content id an `<img>` tag's src names by `cid:`, or null.
     *
     * Decoded first: the sanitiser writes `@` as `&#64;` in an attribute, and
     * a content id nearly always has one. Unquoted too, because
     * imageContentIds() reads a received body as its sender wrote it, before
     * any sanitiser has put quotes round the value.
     */
    private static function cidSourceOf(string $tag): ?string
    {
        // Not after a hyphen: `\b` alone would read a lazy-loader's
        // `data-src` as the image's source.
        if (1 !== preg_match('/(?<![\w-])src\s*=\s*(?:(["\'])(.*?)\1|([^\s"\'>]+))/i', $tag, $src)) {
            return null;
        }

        $value     = '' !== ($src[3] ?? '') ? $src[3] : $src[2];
        $reference = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if (1 !== preg_match('/^cid:\s*<?([^<>\s]+)>?$/i', $reference, $cid)) {
            return null;
        }

        return $cid[1];
    }
}
