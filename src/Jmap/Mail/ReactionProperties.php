<?php

declare(strict_types=1);

namespace App\Jmap\Mail;

use App\Domain\DTO\Mail\Reaction\ConversationReactions;
use App\Domain\DTO\Mail\Reaction\ReactionChip;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Jmap\Account\AccountResolver;
use App\Service\Mail\Reaction\ConversationReactionResolver;
use App\Service\Mail\Reaction\ReactionPolicy;

/**
 * The reaction properties of Email/get (#1151), `urn:plmail:params:jmap:reactions`:
 *
 *   reaction    the emoji, when this Email is a reaction; null otherwise
 *   reactionTo  the id of the Email it is drawn on, when that Email is in its
 *               conversation — a client hides this Email then, as the web
 *               does; null when it stays an Email of its own
 *   reactions   the reactions to this Email, one entry per emoji:
 *               {emoji, count, people, mine} — `people` the names of the others
 *               who chose it, `mine` whether the user did
 *   canReact    whether to offer reacting to it: the user's setting, the
 *               mailbox's send right, and Google's limits (ReactionPolicy)
 *
 * The same answers the conversation view draws, from the same resolver and
 * policy, so an app holds no rule of its own. Read per conversation: each
 * Email's thread is read once however many of its Emails are asked for.
 */
final readonly class ReactionProperties
{
    /** @var list<string> the property names, all asked for by name */
    public const array NAMES = ['reaction', 'reactionTo', 'reactions', 'canReact'];

    public function __construct(
        private ConversationReactionResolver $resolver,
        private ReactionPolicy               $policy,
        private AccountResolver              $accounts,
    ) {}

    /** Whether a get asked for any of them. @param list<mixed>|null $properties */
    public static function asked(?array $properties): bool
    {
        return null !== $properties && [] !== array_intersect(self::NAMES, $properties);
    }

    /**
     * @param list<Message> $messages
     * @param list<mixed>   $properties
     *
     * @return array<int, array<string, mixed>> message id => the asked-for properties
     */
    public function of(User $user, Account $account, array $messages, array $properties): array
    {
        $maySend   = $this->accounts->rights($user, $account)->maySend();
        $byThread  = [];
        $values    = [];

        foreach ($messages as $message) {
            $conversation = $this->conversationOf($message, $byThread);
            $target       = $conversation->targetIdOf($message);

            $all = [
                'reaction'   => $message->reaction,
                'reactionTo' => null === $target ? null : (string) $target,
                'reactions'  => array_map(static fn (ReactionChip $chip): array => [
                    'emoji'  => $chip->emoji,
                    'count'  => $chip->count(),
                    'people' => $chip->people,
                    'mine'   => $chip->mine,
                ], $conversation->chipsOf($message)),
                'canReact'   => $maySend && null === $this->policy->refusal($user, $message, $conversation),
            ];

            $values[(int) $message->id] = array_intersect_key($all, array_flip(array_intersect(self::NAMES, $properties)));
        }

        return $values;
    }

    /** @param array<int, ConversationReactions> $byThread */
    private function conversationOf(Message $message, array &$byThread): ConversationReactions
    {
        $thread = $message->thread;

        if (null === $thread || null === $thread->id) {
            return $this->resolver->of([$message]);
        }

        return $byThread[$thread->id] ??= $this->resolver->of($thread->messages);
    }
}
