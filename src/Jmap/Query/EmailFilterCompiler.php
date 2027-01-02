<?php

declare(strict_types=1);

namespace App\Jmap\Query;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Filter\FilterVocabulary;
use App\Jmap\Protocol\Exception\MethodException;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Repository\Mail\MessageThread\MessageThreadPinRepository;
use App\Service\Mail\HeaderNormalizer;

/**
 * Compiles a JMAP FilterCondition / FilterOperator tree (RFC 8621 §4.4.1) into
 * a SQL fragment over the "message" table aliased as m.
 *
 * SQL rather than DQL on purpose: Email/query returns ids only, so nothing is
 * hydrated, and the conditions that matter most here — jsonb containment for
 * keyword flags, tsvector matching for full-text — have no portable DQL form.
 *
 * Anything not understood raises "unsupportedFilter" rather than being silently
 * dropped: a filter that is quietly ignored returns too many Emails, which a
 * client cannot detect.
 */
final class EmailFilterCompiler
{
    /**
     * Keywords backed by a dedicated column. The rest fall through to the
     * flags json array.
     */
    private const array COLUMN_KEYWORDS = [
        '$seen' => 'm.seen_at',
        '$flagged' => 'm.starred_at',
    ];

    private int $parameterIndex = 0;

    /**
     * The ts_rank of each `text` condition met outside a NOT, for the
     * relevance sort (#1402). Words the filter excludes are not what a
     * message should be ranked by: it matches them by not containing them.
     *
     * @var list<string>
     */
    private array $rankTerms = [];

    /** How many NOT operators enclose the condition being compiled. */
    private int $negations = 0;

    /**
     * @param array<string,mixed> $filter
     */
    public function compile(array $filter): CompiledFilter
    {
        $this->parameterIndex = 0;
        $this->rankTerms      = [];
        $this->negations      = 0;
        $parameters = [];

        // No filter at all is itself a filter: every message. A rule scoped to
        // one account and told to label everything in it is a legitimate thing
        // to want, and JMAP agrees — an absent filter matches all. Only the top
        // level may be empty; an operator group with nothing in it is still a
        // malformed tree, and stays an error below.
        if (0 === count($filter)) {
            return new CompiledFilter('TRUE', []);
        }

        $sql = $this->node($filter, $parameters);

        // Summed rather than the best of them: a message that matches every
        // text condition of an AND ranks above one that matches a single
        // condition of an OR well.
        $rank = [] === $this->rankTerms ? null : '(' . implode(' + ', $this->rankTerms) . ')';

        return new CompiledFilter($sql, $parameters, $rank);
    }

    /**
     * @param array<string,mixed> $filter
     * @param array<string,mixed> $parameters
     */
    private function node(array $filter, array &$parameters): string
    {
        if (true === array_key_exists('operator', $filter)) {
            return $this->operator($filter, $parameters);
        }

        return $this->condition($filter, $parameters);
    }

    /**
     * @param array<string,mixed> $filter
     * @param array<string,mixed> $parameters
     */
    private function operator(array $filter, array &$parameters): string
    {
        $operator = $filter['operator'];
        $conditions = $filter['conditions'] ?? null;

        if (false === is_array($conditions) || 0 === count($conditions)) {
            throw new MethodException('invalidArguments', 'A FilterOperator requires a non-empty "conditions" array.');
        }

        $parts   = [];
        $negated = 'NOT' === $operator;

        if (true === $negated) {
            ++$this->negations;
        }

        foreach ($conditions as $condition) {
            if (false === is_array($condition)) {
                throw new MethodException('invalidArguments', 'Each entry in "conditions" must be an object.');
            }

            $parts[] = $this->node($condition, $parameters);
        }

        if (true === $negated) {
            --$this->negations;
        }

        return match ($operator) {
            'AND' => '('.implode(' AND ', $parts).')',
            'OR' => '('.implode(' OR ', $parts).')',
            'NOT' => 'NOT ('.implode(' OR ', $parts).')',
            default => throw new MethodException('invalidArguments', 'FilterOperator must be AND, OR or NOT.'),
        };
    }

    /**
     * @param array<string,mixed> $filter
     * @param array<string,mixed> $parameters
     */
    private function condition(array $filter, array &$parameters): string
    {
        $parts = [];

        foreach ($filter as $property => $value) {
            $parts[] = $this->property((string) $property, $value, $parameters);
        }

        if (0 === count($parts)) {
            return 'TRUE';
        }

        return '('.implode(' AND ', $parts).')';
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function property(string $property, mixed $value, array &$parameters): string
    {
        return match ($property) {
            'inMailbox' => $this->inMailbox($value, $parameters),
            'inMailboxOtherThan' => $this->inMailboxOtherThan($value, $parameters),
            'before' => $this->dateBound('<', $value, $parameters),
            'after' => $this->dateBound('>=', $value, $parameters),
            'minSize' => $this->sizeBound('>=', $value, $parameters),
            'maxSize' => $this->sizeBound('<', $value, $parameters),
            'hasKeyword' => $this->keyword($value, true, $parameters),
            'notKeyword' => $this->keyword($value, false, $parameters),
            'hasAttachment' => $this->hasAttachment($value),
            'text' => $this->fullText($value, $parameters),
            // Both: an HTML-only message's words are in body_html_text (#477).
            'body' => $this->like(['m.body_text', 'm.body_html_text'], $value, $parameters),
            'subject' => $this->like(['m.subject'], $value, $parameters),
            'from' => $this->like(['m.from_address', 'm.from_name'], $value, $parameters),
            // plMail extensions: the sender exactly, where `from` is any part
            // of address or display name. See FilterVocabulary::SENDER_CONDITIONS.
            'fromAddress' => $this->fromAddress($value, $parameters),
            'fromDomain' => $this->fromDomain($value, $parameters),
            // plMail extensions: the same three values matched whole against
            // a pattern with `*` in it (#899). See PATTERN_CONDITIONS.
            'fromAddressPattern' => $this->fromAddressPattern($value, $parameters),
            'fromDomainPattern' => $this->fromDomainPattern($value, $parameters),
            'subjectPattern' => $this->subjectPattern($value, $parameters),
            'to' => $this->jsonAddressLike('m.to_addresses', $value, $parameters),
            'cc' => $this->jsonAddressLike('m.cc_addresses', $value, $parameters),
            'bcc' => $this->jsonAddressLike('m.bcc_addresses', $value, $parameters),
            // Added for mail rules (see App\Domain\Filter\FilterVocabulary).
            // hasLabel takes a user-scoped Label id, unlike inMailbox, which
            // takes a per-account LabelBinding id — rules have no reason to
            // know about the JMAP id space.
            'hasLabel' => $this->hasLabel($value, true, $parameters),
            'notLabel' => $this->hasLabel($value, false, $parameters),
            'filename' => $this->filename($value, $parameters),
            'listId' => $this->listId($value, $parameters),
            // RFC 8621's own, and a plMail extension beside it (#903).
            'header' => $this->header($value, $parameters),
            'headerPattern' => $this->headerPattern($value, $parameters),
            // plMail extension; see threadCategory() and src/Jmap/README.md.
            'threadCategory' => $this->threadCategory($value, $parameters),
            // plMail extension; see threadInboxTab().
            'threadInboxTab' => $this->threadInboxTab($value, $parameters),
            default => throw new MethodException('unsupportedFilter', sprintf('Filter condition "%s" is not supported.', $property)),
        };
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function inMailbox(mixed $value, array &$parameters): string
    {
        $name  = $this->bind($this->requireIntish($value, 'inMailbox'), $parameters);
        $trash = $this->bind(LabelRole::Trash->value, $parameters);

        // A JMAP Mailbox id is a label_binding id; message_label stores label
        // ids. The subquery bridges the two id spaces.
        //
        // Mail in the bin is in the bin only (#1329), as on the web
        // (MailListQuery::notBinned()) and in EmailMapper's mailboxIds. Spam
        // that is deleted keeps its Spam label, so without the second half
        // the phone's Spam list went on showing it after the delete.
        return sprintf(
            '(EXISTS (SELECT 1 FROM message_label ml
                      WHERE ml.message_id = m.id
                        AND ml.label_id = (SELECT lb.label_id FROM label_binding lb WHERE lb.id = :%1$s))
              AND (%2$s
                   OR EXISTS (SELECT 1 FROM label_binding tb JOIN label tl ON tl.id = tb.label_id
                              WHERE tb.id = :%1$s AND tl.role = :%3$s)))',
            $name,
            self::notBinned($trash),
            $trash,
        );
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function inMailboxOtherThan(mixed $value, array &$parameters): string
    {
        if (false === is_array($value) || 0 === count($value)) {
            throw new MethodException('invalidArguments', '"inMailboxOtherThan" must be a non-empty array of Mailbox ids.');
        }

        $ids = [];

        foreach ($value as $entry) {
            $ids[] = $this->requireIntish($entry, 'inMailboxOtherThan');
        }

        $name  = $this->bind($ids, $parameters);
        $trash = $this->bind(LabelRole::Trash->value, $parameters);

        // Over the mailboxes the Email is in as EmailMapper publishes them:
        // the bin alone for mail in the bin (#1329).
        return sprintf(
            'EXISTS (SELECT 1 FROM message_label ml JOIN label ol ON ol.id = ml.label_id
                     WHERE ml.message_id = m.id
                       AND ml.label_id NOT IN (SELECT lb.label_id FROM label_binding lb WHERE lb.id IN (:%1$s))
                       AND (ol.role = :%2$s OR %3$s))',
            $name,
            $trash,
            self::notBinned($trash),
        );
    }

    /**
     * "…and the Email is not in the bin": it wears no label of the Trash role.
     */
    private static function notBinned(string $trash): string
    {
        return sprintf(
            'NOT EXISTS (SELECT 1 FROM message_label bml JOIN label bl ON bl.id = bml.label_id
                         WHERE bml.message_id = m.id AND bl.role = :%s)',
            $trash,
        );
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function hasLabel(mixed $value, bool $present, array &$parameters): string
    {
        $name = $this->bind($this->requireIntish($value, 'hasLabel'), $parameters);

        $exists = sprintf(
            'EXISTS (SELECT 1 FROM message_label ml WHERE ml.message_id = m.id AND ml.label_id = :%s)',
            $name,
        );

        if (true === $present) {
            return $exists;
        }

        return 'NOT '.$exists;
    }

    /**
     * The conversation's inbox category — the plMail extension that makes the
     * Gmail-style tabs a server-side filter rather than a client-side sieve.
     *
     * **Thread-scoped, not message-scoped, and that is the whole design.**
     * `message.category` is the raw per-message signal; `message_thread.category`
     * is that signal resolved most-recent-wins, and it is what the web inbox
     * filters on (`MessageThreadRepository::findForUnifiedInbox`). Filtering the
     * per-message column instead would put one conversation in two tabs whenever
     * its messages disagreed — a newsletter answered by a human is the ordinary
     * case, not a corner — so the phone and the browser would show different
     * mail under the same tab name.
     *
     * It also has to be the *server* that filters, which is why this condition
     * exists at all rather than the client reading `Thread.category` and hiding
     * rows. `Email/query` windows by position and limit; a client that fetched
     * twenty-five and dropped twenty-three of them would draw a nearly empty
     * Promotions tab under a scrollbar that had already reached the end.
     *
     * A message with no thread never matches, and cannot: the value being
     * filtered on does not exist for it. A thread with a null category matches
     * nothing either, which is deliberate — it is exactly what the web query
     * does, and a JMAP tab that contained conversations the browser's tab did
     * not is the "my phone shows different mail" bug this whole layer is
     * careful about. `app:backfill category` is what fills those in.
     *
     * @param array<string,mixed> $parameters
     */
    private function threadCategory(mixed $value, array &$parameters): string
    {
        if (false === is_string($value)) {
            throw new MethodException('invalidArguments', '"threadCategory" must be a string.');
        }

        $category = MessageCategory::tryFrom($value);

        // invalidArguments rather than unsupportedFilter, and the difference is
        // real: the server supports every category there is, so an unknown token
        // is not a condition it cannot answer — it is a value that names nothing.
        // The description carries the vocabulary because a closed set the caller
        // cannot discover is only marginally better than no set, which is the
        // lesson Mailbox.color paid for.
        if (null === $category) {
            throw new MethodException('invalidArguments', sprintf(
                '"%s" is not a known category. Use one of: %s.',
                $value,
                implode(', ', array_column(MessageCategory::cases(), 'value')),
            ));
        }

        $name = $this->bind($category->value, $parameters);

        return sprintf(
            'EXISTS (SELECT 1 FROM message_thread mt WHERE mt.id = m.thread_id AND mt.category = :%s)',
            $name,
        );
    }

    /**
     * The tab the web shows the conversation in — `urn:plmail:params:jmap:inboxtabs`.
     *
     * threadCategory() above, for a client that knows the reader's tabs: the
     * same conversations the web lists under the same key
     * (MessageThreadRepository::narrowToCategory()), and so the same rules.
     *
     *  - One of the reader's own tabs ("c12") holds what is filed there. No
     *    ownership check is needed in PHP: a category is filed into only by
     *    its owner's filters and drops, so another person's id matches none of
     *    this reader's conversations.
     *  - A built-in tab holds its category, minus what was filed into one of
     *    the reader's own tabs.
     *  - Primary also holds the categories the reader switched off, and a
     *    switched-off tab holds nothing — read from the reader's settings in
     *    the same statement, so this compiler stays free of who is asking.
     *
     * @param array<string,mixed> $parameters
     */
    private function threadInboxTab(mixed $value, array &$parameters): string
    {
        if (false === is_string($value)) {
            throw new MethodException('invalidArguments', '"threadInboxTab" must be a string.');
        }

        if (1 === preg_match('/^c([1-9][0-9]*)$/', $value, $match)) {
            $name = $this->bind((int) $match[1], $parameters);

            return sprintf(
                'EXISTS (SELECT 1 FROM message_thread mt WHERE mt.id = m.thread_id AND mt.user_category_id = :%s)',
                $name,
            );
        }

        $category = MessageCategory::tryFrom($value);

        if (null === $category) {
            throw new MethodException('invalidArguments', sprintf(
                '"%s" is not a tab key. Use an id from InboxTab/get: one of %s, or "c" and the id of one of your own.',
                $value,
                implode(', ', array_column(MessageCategory::cases(), 'value')),
            ));
        }

        $name = $this->bind($category->value, $parameters);

        // jsonb_exists() rather than the `?` operator, which PDO would read as
        // a positional placeholder.
        $condition = MessageCategory::Primary === $category
            ? sprintf('(mt.category = :%1$s OR jsonb_exists(u.category_disabled::jsonb, mt.category))', $name)
            : sprintf('mt.category = :%1$s AND NOT jsonb_exists(u.category_disabled::jsonb, :%1$s)', $name);

        return sprintf(
            'EXISTS (SELECT 1 FROM message_thread mt JOIN account ta ON ta.id = mt.account_id JOIN "user" u ON u.id = ta.usr_id'
            . ' WHERE mt.id = m.thread_id AND mt.user_category_id IS NULL AND %s)',
            $condition,
        );
    }

    /**
     * Matches any attachment's filename. message_part rows exist for inline
     * parts too, but those carry a null filename and so never match.
     *
     * @param array<string,mixed> $parameters
     */
    private function filename(mixed $value, array &$parameters): string
    {
        if (false === is_string($value) || '' === $value) {
            throw new MethodException('invalidArguments', '"filename" must be a non-empty string.');
        }

        $name = $this->bind('%'.$this->escapeLike($value).'%', $parameters);

        return sprintf(
            'EXISTS (SELECT 1 FROM message_part mp WHERE mp.message_id = m.id AND mp.filename ILIKE :%s)',
            $name,
        );
    }

    /**
     * The mailing list: a substring of the List-Id header.
     *
     * @param array<string,mixed> $parameters
     */
    private function listId(mixed $value, array &$parameters): string
    {
        if (false === is_string($value) || '' === $value) {
            throw new MethodException('invalidArguments', '"listId" must be a non-empty string.');
        }

        return $this->headerValues('list-id', '%'.$this->escapeLike($value).'%', $parameters);
    }

    /**
     * RFC 8621's `header`: `[name]` is a message that has the header, and
     * `[name, text]` one with a value of it that contains the text.
     *
     * @param array<string,mixed> $parameters
     */
    private function header(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isHeaderValue('header', $value)) {
            throw new MethodException('invalidArguments', '"header" must be [name] or [name, text], with a valid header name.');
        }

        /** @var array{0: string, 1?: string} $value */
        $text = $value[1] ?? null;

        return $this->headerValues(
            HeaderNormalizer::canonicalName($value[0]),
            null === $text ? null : '%'.$this->escapeLike($text).'%',
            $parameters,
        );
    }

    /**
     * `[name, pattern]`: a value of the header matches the pattern whole.
     *
     * @param array<string,mixed> $parameters
     */
    private function headerPattern(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isHeaderValue('headerPattern', $value)) {
            throw new MethodException('invalidArguments', '"headerPattern" must be [name, pattern], with a valid header name.');
        }

        /** @var array{0: string, 1: string} $value */
        return $this->headerValues(
            HeaderNormalizer::canonicalName($value[0]),
            $this->pattern($value[1]),
            $parameters,
        );
    }

    /**
     * Whether any value of one header is like $like — or, with null, whether
     * the header is there at all.
     *
     * Safe to look the key up directly because HeaderNormalizer canonicalises
     * every header bag at ingest to lowercase, dash-separated names — before
     * that, the same header arrived as "List-Id" from Gmail and "list_id" from
     * php-imap, and a lookup like this matched on one provider only.
     *
     * VALUE BY VALUE, NOT THE BAG AS TEXT. The bag holds a string, or a list of
     * strings where the header repeated — and Delivered-To repeats once per
     * hop. listId used to cast whatever it found to text and search that, which
     * is fine for "contains" but cannot answer a whole-value pattern (#903):
     * the text of a list starts with `["`, and the text of a string with `"`,
     * so nothing anchored at either end could ever match. Each value is
     * compared on its own, unquoted.
     *
     * NULL-SAFE BY CONSTRUCTION. A message with no headers at all, or none of
     * this name, yields no values and so an EXISTS that is false rather than
     * NULL. That matters inside a None group: NOT of NULL is NULL, and the
     * message would match neither "has the header" nor "none of: has the
     * header".
     *
     * @param array<string,mixed> $parameters
     */
    private function headerValues(string $canonicalName, ?string $like, array &$parameters): string
    {
        $key = $this->bind($canonicalName, $parameters);

        $values = sprintf(
            "SELECT 1 FROM jsonb_array_elements_text(
                 CASE jsonb_typeof(m.headers::jsonb -> :%1\$s)
                     WHEN 'array'  THEN m.headers::jsonb -> :%1\$s
                     WHEN 'string' THEN jsonb_build_array(m.headers::jsonb -> :%1\$s)
                     ELSE '[]'::jsonb
                 END
             ) AS hv(value)",
            $key,
        );

        if (null === $like) {
            return sprintf('EXISTS (%s)', $values);
        }

        return sprintf('EXISTS (%s WHERE hv.value ILIKE :%s)', $values, $this->bind($like, $parameters));
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function dateBound(string $comparison, mixed $value, array &$parameters): string
    {
        if (false === is_string($value)) {
            throw new MethodException('invalidArguments', 'Date filters must be UTCDate strings.');
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw new MethodException('invalidArguments', sprintf('"%s" is not a valid UTCDate.', $value));
        }

        $name = $this->bind($date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $parameters);

        return sprintf('%s %s :%s', MessageJmapRepository::DATED_AT, $comparison, $name);
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function sizeBound(string $comparison, mixed $value, array &$parameters): string
    {
        if (false === is_int($value)) {
            throw new MethodException('invalidArguments', 'Size filters must be integers.');
        }

        $name = $this->bind($value, $parameters);

        return sprintf('m.size %s :%s', $comparison, $name);
    }

    /**
     * $seen and $flagged read their dedicated timestamp columns; $draft and
     * $answered fall through to jsonb containment on the IMAP flags array.
     *
     * @param array<string,mixed> $parameters
     */
    private function keyword(mixed $value, bool $present, array &$parameters): string
    {
        if (false === is_string($value)) {
            throw new MethodException('invalidArguments', 'Keyword filters must be strings.');
        }

        // The conversation's pin (#654), not a column of the message: see
        // MessageThreadPinRepository::PINNED_SQL.
        if ('$pinned' === $value) {
            return true === $present ? MessageThreadPinRepository::PINNED_SQL : 'NOT ' . MessageThreadPinRepository::PINNED_SQL;
        }

        $column = self::COLUMN_KEYWORDS[$value] ?? null;

        if (null !== $column) {
            return sprintf('%s IS %s NULL', $column, true === $present ? 'NOT' : '');
        }

        $flag = $this->flagFor($value);
        $name = $this->bind(json_encode([$flag], JSON_THROW_ON_ERROR), $parameters);
        $containment = sprintf('m.flags::jsonb @> :%s::jsonb', $name);

        if (true === $present) {
            return $containment;
        }

        return 'NOT '.$containment;
    }

    private function flagFor(string $keyword): string
    {
        return match ($keyword) {
            '$draft' => MessageFlag::DRAFT->value,
            '$answered' => MessageFlag::ANSWERED->value,
            default => throw new MethodException('unsupportedFilter', sprintf('Keyword "%s" is not supported.', $keyword)),
        };
    }

    private function hasAttachment(mixed $value): string
    {
        if (false === is_bool($value)) {
            throw new MethodException('invalidArguments', '"hasAttachment" must be a boolean.');
        }

        if (true === $value) {
            return 'm.has_attachments = TRUE';
        }

        return 'COALESCE(m.has_attachments, FALSE) = FALSE';
    }

    /**
     * Uses the generated search_vector column, so "text" is a real stemmed
     * search rather than a substring scan.
     *
     * The 'english' config and websearch_to_tsquery both have to match how the
     * column is built (Message::$searchVector) and how MessageThread search
     * queries it — a mismatched config silently returns nothing, since the
     * stemmed tokens never line up.
     *
     * @param array<string,mixed> $parameters
     */
    private function fullText(mixed $value, array &$parameters): string
    {
        if (false === is_string($value) || '' === trim($value)) {
            throw new MethodException('invalidArguments', '"text" must be a non-empty string.');
        }

        $name = $this->bind($value, $parameters);

        if (0 === $this->negations) {
            $this->rankTerms[] = sprintf('ts_rank(m.search_vector, websearch_to_tsquery(\'english\', :%s))', $name);
        }

        return sprintf('m.search_vector @@ websearch_to_tsquery(\'english\', :%s)', $name);
    }

    /**
     * @param list<string>          $columns
     * @param array<string,mixed>   $parameters
     */
    private function like(array $columns, mixed $value, array &$parameters): string
    {
        if (false === is_string($value) || '' === $value) {
            throw new MethodException('invalidArguments', 'Text filters must be non-empty strings.');
        }

        $name = $this->bind('%'.$this->escapeLike($value).'%', $parameters);
        $parts = [];

        foreach ($columns as $column) {
            $parts[] = sprintf('%s ILIKE :%s', $column, $name);
        }

        return '('.implode(' OR ', $parts).')';
    }

    /**
     * The sender's address, whole and case-insensitively.
     *
     * Equality on the address column alone — not the display name, which the
     * sender chooses and which `from` matches for exactly that reason.
     *
     * @param array<string,mixed> $parameters
     */
    private function fromAddress(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isSenderValue('fromAddress', $value)) {
            throw new MethodException('invalidArguments', '"fromAddress" must be a whole email address.');
        }

        $name = $this->bind(mb_strtolower((string) $value), $parameters);

        return sprintf('LOWER(m.from_address) = :%s', $name);
    }

    /**
     * Everything after the `@` of the sender's address, whole.
     *
     * A suffix match anchored on the `@`, which is what makes it the domain
     * and not the end of one: `example.com` matches `a@example.com` and
     * neither `a@notexample.com` nor `a@mail.example.com`.
     *
     * @param array<string,mixed> $parameters
     */
    private function fromDomain(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isSenderValue('fromDomain', $value)) {
            throw new MethodException('invalidArguments', '"fromDomain" must be a domain, without the @.');
        }

        $name = $this->bind('%@'.$this->escapeLike(mb_strtolower((string) $value)), $parameters);

        return sprintf('LOWER(m.from_address) LIKE :%s', $name);
    }

    /**
     * The sender's whole address against a pattern: `invoice-*@example.com`.
     *
     * The three pattern conditions are COALESCEd to false where the column is
     * empty, which the older conditions beside them are not: a message with no
     * subject does not match "Subject matches Order * shipped", so it has to
     * match "None of: Subject matches Order * shipped" — and NOT of a NULL
     * comparison is NULL, which would leave it out of both.
     *
     * @param array<string,mixed> $parameters
     */
    private function fromAddressPattern(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isPatternValue('fromAddressPattern', $value)) {
            throw new MethodException('invalidArguments', '"fromAddressPattern" must be an address pattern with an @.');
        }

        $name = $this->bind($this->pattern(mb_strtolower((string) $value)), $parameters);

        return sprintf('COALESCE(LOWER(m.from_address) LIKE :%s, FALSE)', $name);
    }

    /**
     * The sender's whole domain against a pattern: `*.example.com`.
     *
     * The domain is cut out first — everything after the LAST `@` — rather
     * than the pattern being glued to "%@" the way fromDomain() does it, so a
     * `*` can only ever stand for part of the domain. Glued, a star at the
     * front could run back over the `@` into the local part of an address that
     * has a quoted `@` in it, and a sender chooses their local part.
     *
     * @param array<string,mixed> $parameters
     */
    private function fromDomainPattern(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isPatternValue('fromDomainPattern', $value)) {
            throw new MethodException('invalidArguments', '"fromDomainPattern" must be a domain pattern, without the @.');
        }

        $name = $this->bind($this->pattern(mb_strtolower((string) $value)), $parameters);

        return sprintf("COALESCE(SUBSTRING(LOWER(m.from_address) FROM '@([^@]*)\$') LIKE :%s, FALSE)", $name);
    }

    /**
     * The whole subject against a pattern: `Order * shipped`.
     *
     * @param array<string,mixed> $parameters
     */
    private function subjectPattern(mixed $value, array &$parameters): string
    {
        if (false === FilterVocabulary::isPatternValue('subjectPattern', $value)) {
            throw new MethodException('invalidArguments', '"subjectPattern" must be a non-empty string.');
        }

        $name = $this->bind($this->pattern((string) $value), $parameters);

        return sprintf('COALESCE(m.subject ILIKE :%s, FALSE)', $name);
    }

    /**
     * A filter pattern as a LIKE pattern: `*` becomes `%`, and everything else
     * — LIKE's own `%` and `_` included — is escaped to mean itself.
     *
     * Escaped first and translated second, so a star typed by the user is the
     * only thing that ever becomes a wildcard: escapeLike() does not touch `*`.
     */
    private function pattern(string $value): string
    {
        return str_replace('*', '%', $this->escapeLike($value));
    }

    /**
     * to/cc/bcc are json arrays of {name, address}; matching is a substring
     * scan over the serialised array, which covers both fields at once.
     *
     * @param array<string,mixed> $parameters
     */
    private function jsonAddressLike(string $column, mixed $value, array &$parameters): string
    {
        if (false === is_string($value) || '' === $value) {
            throw new MethodException('invalidArguments', 'Address filters must be non-empty strings.');
        }

        $name = $this->bind('%'.$this->escapeLike($value).'%', $parameters);

        return sprintf('%s::text ILIKE :%s', $column, $name);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function requireIntish(mixed $value, string $property): int
    {
        if (true === is_int($value)) {
            return $value;
        }

        if (true === is_string($value) && true === ctype_digit($value)) {
            return (int) $value;
        }

        throw new MethodException('invalidArguments', sprintf('"%s" must be a Mailbox id.', $property));
    }

    /**
     * @param array<string,mixed> $parameters
     */
    private function bind(mixed $value, array &$parameters): string
    {
        $name = 'f'.$this->parameterIndex;
        ++$this->parameterIndex;
        $parameters[$name] = $value;

        return $name;
    }
}
