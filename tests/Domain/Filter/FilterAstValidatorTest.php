<?php

declare(strict_types=1);

namespace App\Tests\Domain\Filter;

use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\InvalidFilterException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validator guards a SQL compiler and stands between the browser and
 * stored rule state, so its job is to reject — never to sanitise. A silently
 * dropped condition widens the rule, and a filter that matches MORE mail than
 * the user asked for is the one outcome a rules engine must never produce.
 */
final class FilterAstValidatorTest extends TestCase
{
    private FilterAstValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new FilterAstValidator();
    }

    /**
     * @return iterable<string, array{array<string,mixed>}>
     */
    public static function validProvider(): iterable
    {
        // No conditions means every message, which is a rule somebody may want:
        // act on everything arriving in one account. It used to be rejected,
        // which made "label all of this account" impossible to express.
        yield 'no conditions'         => [[]];
        yield 'single text condition' => [['subject' => 'invoice']];
        yield 'implicit AND'          => [['subject' => 'invoice', 'hasAttachment' => true]];
        yield 'label id'              => [['hasLabel' => 7]];
        yield 'keyword'               => [['hasKeyword' => '$seen']];
        yield 'date'                  => [['after' => '2026-01-01T00:00:00Z']];
        // Available now that Postgres does the matching — search_vector gives
        // real stemming, which no PHP-side twin could have reproduced.
        yield 'full text'             => [['text' => 'invoice']];
        yield 'list id'               => [['listId' => 'acme.test']];
        yield 'exact sender'          => [['fromAddress' => 'billing@acme.test']];
        yield 'sender domain'         => [['fromDomain' => 'acme.test']];
        // Patterns (#899): `*` anywhere, an address pattern with its @, a
        // domain pattern without one, and a lone star, which is legal and
        // simply broad — the live count says so before it is saved.
        yield 'address pattern'       => [['fromAddressPattern' => 'invoice-*@example.com']];
        yield 'address pattern, star domain' => [['fromAddressPattern' => 'noreply@*']];
        yield 'domain pattern'        => [['fromDomainPattern' => '*.example.com']];
        yield 'domain pattern, no star' => [['fromDomainPattern' => 'example.com']];
        yield 'subject pattern'       => [['subjectPattern' => 'Order * shipped']];
        yield 'subject pattern, lone star' => [['subjectPattern' => '*']];
        // Headers (#903): RFC 8621's [name] and [name, text], and a pattern.
        yield 'header present'        => [['header' => ['X-Original-To']]];
        yield 'header contains'       => [['header' => ['Delivered-To', 'alias@']]];
        yield 'header pattern'        => [['headerPattern' => ['Delivered-To', 'alias-*@example.com']]];
        yield 'header pattern, exact' => [['headerPattern' => ['Reply-To', 'billing@example.com']]];
        yield 'operator tree'         => [[
            'operator' => 'AND',
            'conditions' => [
                ['from' => 'billing@'],
                ['operator' => 'NOT', 'conditions' => [['subject' => 'receipt']]],
            ],
        ]];
    }

    /**
     * @param array<string,mixed> $ast
     */
    #[DataProvider('validProvider')]
    public function testAcceptsSupportedTrees(array $ast): void
    {
        $this->validator->validate($ast);

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return iterable<string, array{array<string,mixed>}>
     */
    public static function invalidProvider(): iterable
    {
        // Excluded from rules on purpose — see FilterVocabulary.
        yield 'inMailbox is JMAP-only'      => [['inMailbox' => 3]];

        // A header condition is a list, as RFC 8621 has it: a bare string
        // would be read as neither a name nor a value.
        yield 'header given a string'       => [['header' => 'List-Id']];
        yield 'header with no name'         => [['header' => []]];
        yield 'header with three entries'   => [['header' => ['X-To', 'a', 'b']]];
        yield 'header name with its colon'  => [['header' => ['X-To:', 'alias']]];
        yield 'header name with a space'    => [['header' => ['X To']]];
        yield 'header name too long'        => [['header' => [str_repeat('x', 101)]]];
        yield 'header with blank text'      => [['header' => ['X-To', '  ']]];
        yield 'header keyed, not listed'    => [['header' => ['name' => 'X-To']]];
        yield 'header pattern with no pattern' => [['headerPattern' => ['X-To']]];
        // Patterns: the shape each compares against.
        yield 'address pattern without an @' => [['fromAddressPattern' => 'invoice-*']];
        yield 'domain pattern with an @'     => [['fromDomainPattern' => '*@example.com']];
        yield 'address pattern with a space' => [['fromAddressPattern' => 'invoice *@example.com']];
        yield 'blank subject pattern'        => [['subjectPattern' => ' ']];
        yield 'pattern given a list'         => [['subjectPattern' => ['Order *']]];

        yield 'unknown condition'    => [['subjectt' => 'typo']];
        yield 'bad operator'         => [['operator' => 'XOR', 'conditions' => [['subject' => 'x']]]];
        yield 'empty group'          => [['operator' => 'AND', 'conditions' => []]];
        yield 'stray key on group'   => [['operator' => 'AND', 'conditions' => [['subject' => 'x']], 'subject' => 'y']];
        yield 'blank text'           => [['subject' => '   ']];
        // The sender conditions compare whole values, so a value that is not
        // one would be stored and then match nothing, silently.
        yield 'sender without an @'  => [['fromAddress' => 'acme.test']];
        yield 'sender with no local part' => [['fromAddress' => '@acme.test']];
        yield 'sender with a space'  => [['fromAddress' => 'billing @acme.test']];
        yield 'domain with an @'     => [['fromDomain' => '@acme.test']];
        yield 'domain given an address' => [['fromDomain' => 'billing@acme.test']];
        yield 'blank domain'         => [['fromDomain' => '']];
        yield 'text given a number'  => [['subject' => 42]];
        yield 'size given a string'  => [['minSize' => '100']];
        yield 'bool given a string'  => [['hasAttachment' => 'yes']];
        yield 'unknown keyword'      => [['hasKeyword' => '$important']];
        yield 'unparseable date'     => [['before' => 'the day before yesterday-ish']];
    }

    /**
     * @param array<string,mixed> $ast
     */
    #[DataProvider('invalidProvider')]
    public function testRejectsEverythingElse(array $ast): void
    {
        $this->expectException(InvalidFilterException::class);

        $this->validator->validate($ast);
    }

    /**
     * Unbounded nesting is a denial-of-service with no legitimate use — no
     * human builds an eleven-deep filter by hand.
     */
    public function testRejectsRunawayNesting(): void
    {
        $ast = ['subject' => 'deep'];

        for ($i = 0; $i < 12; $i++) {
            $ast = ['operator' => 'AND', 'conditions' => [$ast]];
        }

        $this->expectException(InvalidFilterException::class);

        $this->validator->validate($ast);
    }
}
