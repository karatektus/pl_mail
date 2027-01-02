<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Jmap\Method\Mail\EmailQueryMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Query\EmailQueryRunner;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;

/**
 * Email/query sorts by relevance, as the web's search can (#1402).
 *
 * The apps follow the user's search order (`searchSort`), and until this only
 * newest first could be asked for: anything else was unsupportedSort. The
 * claim here is the ordering itself — a subject match above a body match,
 * whatever their dates — and that ties fall back to newest first, as the
 * web's SearchSortOrder::Relevance breaks them.
 */
final class EmailQueryRelevanceTest extends JmapTestCase
{
    private string $inSubject;
    private string $inBody;

    protected function setUp(): void
    {
        parent::setUp();

        // The better match is the OLDER one, so a date order and a relevance
        // order cannot agree by accident.
        $this->inSubject = $this->mail('Quarterly figures', 'See attached.', '-3 days');
        $this->inBody    = $this->mail('Catching up', 'And the quarterly figures are late again.', '-1 hour');
    }

    public function testASubjectMatchRanksAboveABodyMatchRatherThanTheNewerMail(): void
    {
        $ids = $this->search([['property' => EmailQueryRunner::RELEVANCE, 'isAscending' => false]]);

        self::assertSame([$this->inSubject, $this->inBody], $ids);
    }

    public function testTheSameSearchByDateStillListsTheNewerMailFirst(): void
    {
        $ids = $this->search([['property' => 'receivedAt', 'isAscending' => false]]);

        self::assertSame([$this->inBody, $this->inSubject], $ids);
    }

    public function testEqualRanksFallBackToNewestFirst(): void
    {
        $older = $this->mail('Budget', 'nothing else', '-2 days');
        $newer = $this->mail('Budget', 'nothing else', '-1 day');

        $ids = $this->query(
            ['text' => 'budget'],
            [['property' => EmailQueryRunner::RELEVANCE, 'isAscending' => false]],
        );

        self::assertSame([$newer, $older], $ids);
    }

    public function testATextConditionUnderANotExcludesRatherThanBreakingTheSort(): void
    {
        // "late" is only in the body match. Under NOT it leaves that mail out,
        // and is kept out of the rank: a NOT's words are matched by their
        // absence, so ranking by them would only add zero.
        $ids = $this->query(
            ['operator' => 'AND', 'conditions' => [
                ['text' => 'quarterly'],
                ['operator' => 'NOT', 'conditions' => [['text' => 'late']]],
            ]],
            [['property' => EmailQueryRunner::RELEVANCE, 'isAscending' => false]],
        );

        self::assertSame([$this->inSubject], $ids);
    }

    public function testAnUnknownSortIsStillRefused(): void
    {
        $this->expectException(MethodException::class);

        $this->search([['property' => 'loudness']]);
    }

    public function testTheSessionListsRelevanceAmongTheSortOptions(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);
        $mail    = $session['accounts'][$this->accountId()]['accountCapabilities']['urn:ietf:params:jmap:mail'];

        self::assertContains(EmailQueryRunner::RELEVANCE, $mail['emailQuerySortOptions']);
    }

    /**
     * @param list<array<string, mixed>> $sort
     *
     * @return list<string>
     */
    private function search(array $sort): array
    {
        return $this->query(['text' => 'quarterly figures'], $sort);
    }

    /**
     * @param array<string, mixed>       $filter
     * @param list<array<string, mixed>> $sort
     *
     * @return list<string>
     */
    private function query(array $filter, array $sort): array
    {
        return self::getContainer()->get(EmailQueryMethod::class)->handle(
            ['accountId' => $this->accountId(), 'filter' => $filter, 'sort' => $sort],
            $this->context(),
        )['ids'];
    }

    private function mail(string $subject, string $body, string $received): string
    {
        $message = $this->receivedMessage([LabelRole::Inbox]);
        $message->subject    = $subject;
        $message->bodyText   = $body;
        $message->receivedAt = new \DateTimeImmutable($received);
        $this->em->flush();

        return (string) $message->id;
    }
}
