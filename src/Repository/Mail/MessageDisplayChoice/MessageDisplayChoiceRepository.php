<?php

declare(strict_types=1);

namespace App\Repository\Mail\MessageDisplayChoice;

use App\Entity\Mail\Message;
use App\Entity\Mail\MessageDisplayChoice;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * One person's choices for one message (#1188). Every method takes the person,
 * and reads or writes nobody else's.
 *
 * @extends ServiceEntityRepository<MessageDisplayChoice>
 */
class MessageDisplayChoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MessageDisplayChoice::class);
    }

    /**
     * The choices a person made on any of these messages, for a whole
     * conversation in one read (ThreadSenderFacts). A message without one is
     * not in the answer.
     *
     * Plain values rather than entities: the writes below go past the entity
     * manager, which would go on answering from before them.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, array{imagesShown: ?bool, shownAsSent: ?bool}> by message id
     */
    public function choicesAmong(User $user, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('choice')
            ->select('IDENTITY(choice.message) AS message', 'choice.imagesShown', 'choice.shownAsSent')
            ->andWhere('choice.usr = :user')
            ->andWhere('choice.message IN (:messages)')
            ->setParameter('user', $user)
            ->setParameter('messages', $messageIds)
            ->getQuery()
            ->getArrayResult();

        $choices = [];

        foreach ($rows as $row) {
            $choices[(int) $row['message']] = ['imagesShown' => $row['imagesShown'], 'shownAsSent' => $row['shownAsSent']];
        }

        return $choices;
    }

    /** "Show images" (true) or "Block images" (false); null forgets the choice, for the allowlist to decide. */
    public function keepImages(User $user, Message $message, ?bool $shown): void
    {
        $this->keep($user, $message, 'images_shown', $shown);
    }

    /** "Show as sent" (true) or "Show dark" (false); null forgets the choice, for the sender's list to decide. */
    public function keepAsSent(User $user, Message $message, ?bool $asSent): void
    {
        $this->keep($user, $message, 'shown_as_sent', $asSent);
    }

    /** @param 'images_shown'|'shown_as_sent' $column */
    private function keep(User $user, Message $message, string $column, ?bool $choice): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            sprintf(
                <<<'SQL'
                    INSERT INTO message_display_choice (message_id, usr_id, %1$s)
                    VALUES (:message, :user, :choice)
                    ON CONFLICT (message_id, usr_id) DO UPDATE SET %1$s = EXCLUDED.%1$s
                SQL,
                $column,
            ),
            ['message' => $message->id, 'user' => $user->id, 'choice' => $choice],
            ['choice' => null === $choice ? ParameterType::NULL : ParameterType::BOOLEAN],
        );
    }
}
