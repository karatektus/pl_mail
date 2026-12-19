<?php

declare(strict_types=1);

namespace App\Service\Mail\Mime;

use App\Domain\Helper\EmailReaction;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * The body of a reaction going out (#1151): a multipart/alternative of a plain
 * part, the reaction itself, and an HTML part, in that order.
 *
 * The order is Google's recommendation, and it is not cosmetic. Some clients
 * show the last alternative they can, some the first: with the reaction in
 * the middle, both kinds land on a part that says "Paul reacted ❤️" in words,
 * and Gmail finds the reaction wherever it is. Email::text() and ->html() can
 * build only the two-part shape, which is why the body is set whole here, as
 * ReadReceiptSender does for its report.
 */
final class ReactionBody
{
    public static function of(string $text, string $emoji, string $html): AlternativePart
    {
        return new AlternativePart(
            new TextPart($text, 'utf-8', 'plain'),
            new TextPart(EmailReaction::json($emoji), 'utf-8', EmailReaction::MIME_SUBTYPE),
            new TextPart($html, 'utf-8', 'html'),
        );
    }
}
