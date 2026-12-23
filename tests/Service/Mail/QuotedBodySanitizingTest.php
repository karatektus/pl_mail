<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\MailBodySanitizer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * sanitizeQuotedBody(): the mail allow-list with one door opened, `cid:` on an
 * image, and no other.
 *
 * The quote under a reply or a forward used to go through sanitizeFragment(),
 * which has no `cid:` scheme, so every embedded picture arrived as an `<img>`
 * with no src and the screenshot a mail was forwarded for vanished (#1206).
 * Opening that scheme is a change to a security boundary — the quote is a
 * stranger's HTML rendered into the app's own document — so what must stay
 * shut is pinned beside what was opened: `cid:` as a link, script, and the
 * composer's own markers, which a sender must not be able to plant.
 *
 * A plain TestCase, as the other allow-list tests are: the sanitiser needs no
 * container for a body that belongs to no message.
 */
final class QuotedBodySanitizingTest extends TestCase
{
    private MailBodySanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new MailBodySanitizer(self::createStub(UrlGeneratorInterface::class), new NullLogger());
    }

    /** The `@` comes back decoded, or the mailer pairs the reference with nothing. */
    public function testAnEmbeddedImageKeepsItsReference(): void
    {
        $html = $this->sanitizer->sanitizeQuotedBody('<p><img src="cid:shot@example.test" alt="screenshot"></p>');

        self::assertStringContainsString('src="cid:shot@example.test"', $html);
    }

    public function testACidLinkIsStillRefused(): void
    {
        $html = $this->sanitizer->sanitizeQuotedBody('<a href="cid:shot@example.test">open</a>');

        self::assertStringNotContainsString('cid:', $html);
        self::assertStringContainsString('open', $html);
    }

    public function testScriptStillDoesNotSurvive(): void
    {
        $html = $this->sanitizer->sanitizeQuotedBody('<img src="cid:x@example.test" onerror="alert(1)"><script>alert(2)</script>');

        self::assertStringNotContainsString('onerror', $html);
        self::assertStringNotContainsString('alert', $html);
    }

    /**
     * A sender who plants `data-cid` could claim one of the draft's own parts;
     * one who plants `data-quoted` could pass their text off as the user's.
     */
    public function testTheComposersMarkersCannotArriveInAStrangersMail(): void
    {
        $html = $this->sanitizer->sanitizeQuotedBody(
            '<div data-quoted="1"><img data-cid="mine@plmail" src="cid:x@example.test"></div>',
        );

        self::assertStringNotContainsString('data-', $html);
        self::assertStringContainsString('src="cid:x@example.test"', $html);
    }
}
