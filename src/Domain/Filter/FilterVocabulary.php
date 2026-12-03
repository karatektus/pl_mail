<?php

declare(strict_types=1);

namespace App\Domain\Filter;

/**
 * The condition vocabulary a mail rule may use.
 *
 * A near-subset of what EmailFilterCompiler accepts for JMAP. Rules are matched
 * by Postgres through the same compiler, so anything the compiler understands
 * is available — including `text`, which uses the generated tsvector column and
 * so does real stemming.
 *
 * Two things are still excluded, for reasons that are about meaning rather than
 * capability:
 *
 *   inMailbox, inMailboxOtherThan
 *       Addressed by LabelBinding id, which only means something inside JMAP,
 *       where a Mailbox is per-account. Rules use hasLabel/notLabel, which take
 *       a user-scoped Label id — the thing a person actually picks in the UI.
 *
 *   Anything matching on data written later than the id-granting flush
 *       Matching happens in SQL against the stored row, so a condition over a
 *       field a sync path sets after that flush would silently never match.
 *       Nothing in this vocabulary does; see MailRuleEngine for the ordering.
 */
final class FilterVocabulary
{
    /** Conditions taking a non-empty string, matched as a substring. */
    public const array TEXT_CONDITIONS = [
        'from',
        'to',
        'cc',
        'bcc',
        'subject',
        'body',
        'filename',
        'text',
        'listId',
    ];

    /**
     * Conditions over the sender that match the whole of something, where
     * `from` matches any part of it.
     *
     *   fromAddress  the sender's address is exactly this one
     *   fromDomain   the part of the sender's address after the `@` is exactly
     *                this — no `@`, and a subdomain is a different domain
     *
     * `from` is a substring over address and display name, which is the right
     * tool for "anything mentioning Acme" and the wrong one for "this sender":
     * `a@x.de` also matches `ba@x.de`, and a display name can be made to
     * contain any address at all. A rule that files a sender under Spam needs
     * to mean that sender and nobody whose address merely ends the same way.
     *
     * Case does not matter for either; nothing else is loosened.
     */
    public const array SENDER_CONDITIONS = [
        'fromAddress',
        'fromDomain',
    ];

    /**
     * Conditions taking a pattern in which `*` stands for any run of
     * characters, none included (#899). Everything else is literal.
     *
     *   fromAddressPattern  the sender's whole address: `invoice-*@example.com`
     *   fromDomainPattern   the sender's whole domain: `*.example.com` matches
     *                       `alerts.example.com` and `eu.alerts.example.com`,
     *                       and neither `example.com` nor
     *                       `example.com.other.net`
     *   subjectPattern      the whole subject: `Order * shipped`
     *
     * WHOLE-VALUE, LIKE SIEVE'S `:matches`. A pattern that floated inside the
     * value would make `*.example.com` match `a.example.com.other.net`, which
     * is exactly the false positive a domain pattern is written to avoid; and
     * floating is one `*` away for anyone who wants it (`*invoice*`). Sieve's
     * `?` is left out on purpose: a question mark is ordinary text in a
     * subject, and making it a wildcard would turn "Coming on Friday?" into a
     * pattern its author did not write.
     *
     * Separate conditions rather than a mode on the existing ones, because a
     * stored rule says which comparison it makes by its key alone. A `*` typed
     * into "Subject contains" keeps meaning a star.
     */
    public const array PATTERN_CONDITIONS = [
        'fromAddressPattern',
        'fromDomainPattern',
        'subjectPattern',
    ];

    /**
     * Conditions over any header, by name (#903).
     *
     *   header         RFC 8621's own condition: `[name]` matches a message
     *                  that has the header at all, `[name, text]` one where a
     *                  value of it contains the text
     *   headerPattern  `[name, pattern]`: a value of it matches the pattern
     *                  whole, with the PATTERN_CONDITIONS rules. With no `*`
     *                  that is "is exactly"
     *
     * For what the common fields do not cover: the address a forwarded or
     * BCC'd message was really delivered to (Delivered-To, X-Original-To),
     * Reply-To, Sender, a provider's own headers. A message without the header
     * matches neither, positive or not; nothing is inferred from other fields.
     *
     * The name is matched the way HeaderNormalizer stores it, so "Delivered-To",
     * "delivered-to" and php-imap's "delivered_to" are one header.
     */
    public const array HEADER_CONDITIONS = [
        'header',
        'headerPattern',
    ];

    /**
     * Longer than any header name in real mail; a bound so the validator, not
     * the database, is what refuses a pasted paragraph.
     */
    public const int MAX_HEADER_NAME = 100;

    /** Conditions taking an integer. */
    public const array INT_CONDITIONS = [
        'minSize',
        'maxSize',
        'hasLabel',
        'notLabel',
    ];

    /** Conditions taking a UTCDate string. */
    public const array DATE_CONDITIONS = [
        'before',
        'after',
    ];

    /** Conditions taking a boolean. */
    public const array BOOL_CONDITIONS = [
        'hasAttachment',
    ];

    /** Conditions taking one of KEYWORDS. */
    public const array KEYWORD_CONDITIONS = [
        'hasKeyword',
        'notKeyword',
    ];

    public const array KEYWORDS = [
        '$seen',
        '$flagged',
        '$draft',
        '$answered',
    ];

    public const array OPERATORS = ['AND', 'OR', 'NOT'];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_merge(
            self::TEXT_CONDITIONS,
            self::SENDER_CONDITIONS,
            self::PATTERN_CONDITIONS,
            self::HEADER_CONDITIONS,
            self::INT_CONDITIONS,
            self::DATE_CONDITIONS,
            self::BOOL_CONDITIONS,
            self::KEYWORD_CONDITIONS,
        );
    }

    /**
     * Whether a value is one a sender condition can match on.
     *
     * One definition for the validator, which refuses to store anything else,
     * and the compiler, which JMAP reaches without going through the
     * validator. Deliberately loose about what an address looks like — the
     * column holds whatever the mail said — and strict only about the shape
     * the comparison depends on: an address has something either side of an
     * `@`, a domain has no `@` in it, and neither has whitespace.
     */
    public static function isSenderValue(string $condition, mixed $value): bool
    {
        if (false === is_string($value) || '' === $value || 1 === preg_match('/\s/u', $value)) {
            return false;
        }

        $at = strrpos($value, '@');

        if ('fromDomain' === $condition) {
            return false === $at;
        }

        return false !== $at && $at > 0 && $at < strlen($value) - 1;
    }

    /**
     * Whether a value is one a pattern condition can match on.
     *
     * Shaped like isSenderValue() and for the same reason — one definition for
     * the validator and the compiler. The address pattern needs its `@`, or it
     * could only ever be compared with addresses that have none; the domain
     * pattern must not have one. Neither may contain whitespace, which no
     * address or domain does. A subject pattern is any text that is not blank.
     */
    public static function isPatternValue(string $condition, mixed $value): bool
    {
        if (false === is_string($value) || '' === trim($value)) {
            return false;
        }

        if ('subjectPattern' === $condition) {
            return true;
        }

        if (1 === preg_match('/\s/u', $value)) {
            return false;
        }

        $hasAt = str_contains($value, '@');

        return 'fromDomainPattern' === $condition ? false === $hasAt : true === $hasAt;
    }

    /**
     * Whether a value is one a header condition can match on: a list holding a
     * header name and, for `header`, optionally the text to look for — for
     * `headerPattern`, always the pattern.
     *
     * The name is what RFC 5322 allows in a field name: printable ASCII
     * without the colon, so a value pasted with its colon ("X-To:") is refused
     * rather than turned into a header nobody sends.
     */
    public static function isHeaderValue(string $condition, mixed $value): bool
    {
        if (false === is_array($value) || false === array_is_list($value)) {
            return false;
        }

        $count = count($value);

        if (1 > $count || 2 < $count || ('headerPattern' === $condition && 2 !== $count)) {
            return false;
        }

        $name = $value[0];

        if (false === is_string($name) || self::MAX_HEADER_NAME < strlen($name) || 1 !== preg_match('/^[\x21-\x39\x3B-\x7E]+$/', $name)) {
            return false;
        }

        if (1 === $count) {
            return true;
        }

        return true === is_string($value[1]) && '' !== trim($value[1]);
    }

    public static function supports(string $condition): bool
    {
        return in_array($condition, self::all(), true);
    }
}
