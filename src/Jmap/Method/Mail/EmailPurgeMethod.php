<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Entity\Mail\Message;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Service\Mail\MailPlacement;
use App\Service\Mail\MessagePurger;

/**
 * "Email/purge" — plMail extension, `urn:plmail:params:jmap:disposal` (#1401).
 *
 *   ["Email/purge", {"accountId": "7", "ids": ["456", "457"]}, "p"]
 *   → {"accountId": "7", "purged": ["456"],
 *      "notPurged": {"457": {"type": "notDiscarded", …}}, "newState": "…"}
 *
 * Deletes mail for good, here and at the provider: the web's delete-now
 * buttons, for an app. Email/set destroy cannot be that. It moves mail to
 * Trash (EmailSetMethod says why), and a client that knows only RFC 8621 is
 * right to expect a destroy it can still undo from the bin. So the one
 * operation here that cannot be undone has a name of its own, which a client
 * has to ask for on purpose.
 *
 * It keeps the web's two rules:
 *
 * - **The user's switch.** With Delete now off (Settings → Inbox → Disposal,
 *   `deleteNowButtons`) the whole call is refused, as ThreadStatusController
 *   refuses the POST. The capability's `deleteNow` says so before a client
 *   draws the button.
 * - **Only mail already thrown away**, in Trash or Spam (MailPlacement). Any
 *   other Email is `notDiscarded` and stays where it is. Emptying the bin is
 *   therefore Email/query on Trash, then this, a page at a time.
 *
 * The web queues a whole view for a worker; this takes an explicit list,
 * bounded like Email/set by `maxObjectsInSet`, so a call finishes in the
 * request. MessagePurger does the rest: the provider first, then the rows,
 * files and raw source, and the destroyed Emails and any emptied Threads
 * reach Email/changes and Thread/changes.
 *
 * Errors:
 *   forbidden         Delete now is off, or this mailbox may not be organized
 *   invalidArguments  no "ids", or not a list of strings
 *   requestTooLarge   more ids than maxObjectsInSet
 *
 * Per id in notPurged: notFound, notDiscarded.
 */
final readonly class EmailPurgeMethod implements JmapMethod
{
    /** The Session's maxObjectsInSet: one purge is one request's worth. */
    private const int MAX_IDS = 500;

    public function __construct(
        private AccountResolver       $accountResolver,
        private MessageJmapRepository $messages,
        private MailPlacement         $placement,
        private MessagePurger         $purger,
        private StateManager          $stateManager,
    ) {}

    public function name(): string
    {
        return 'Email/purge';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        // Organize, as trashing is: the web's purge asks MailboxVoter::ORGANIZE.
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Organize);

        if (false === $context->user->deleteNowButtons) {
            throw new MethodException('forbidden', 'Deleting for good is switched off in Settings → Inbox → Disposal.');
        }

        $ids = $arguments['ids'] ?? null;

        if (false === is_array($ids) || false === array_is_list($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be a list of Email ids.');
        }

        if (count($ids) > self::MAX_IDS) {
            throw new MethodException('requestTooLarge', sprintf('At most %d ids per call.', self::MAX_IDS));
        }

        /** @var array<string, string> $requested Email id as asked => the stored id it names */
        $requested = [];

        foreach ($ids as $id) {
            if (false === is_string($id) || '' === $id) {
                throw new MethodException('invalidArguments', 'Each id must be a non-empty string.');
            }

            $requested[$id] = (string) ($context->resolveId($id) ?? $id);
        }

        $found = [];

        foreach ($this->messages->findByAccountAndIds((int) $account->id, array_map(intval(...), array_values($requested))) as $message) {
            $found[(string) $message->id] = $message;
        }

        $purge     = [];
        $purged    = [];
        $notPurged = [];

        foreach ($requested as $asked => $stored) {
            // PHP turns a numeric-string key into an int, and every Email id
            // here is numeric: `purged` would come back as numbers, which is
            // not what the client sent and not a JMAP id.
            $asked   = (string) $asked;
            $message = $found[$stored] ?? null;

            if (false === $message instanceof Message) {
                $notPurged[$asked] = ['type' => 'notFound', 'description' => 'No such Email in this account.'];

                continue;
            }

            if (false === $this->placement->isDiscarded($message)) {
                $notPurged[$asked] = [
                    'type'        => 'notDiscarded',
                    'description' => 'Only mail already in the trash or in spam can be deleted for good.',
                ];

                continue;
            }

            // The same Email named twice is purged once and reported once.
            if (false === isset($purge[$stored])) {
                $purge[$stored] = $message;
                $purged[]       = $asked;
            }
        }

        $this->purger->purge(array_values($purge));

        return [
            'accountId' => (string) $account->id,
            'purged'    => $purged,
            // An object even when its keys would read as a list ("0", "1").
            'notPurged' => (object) $notPurged,
            'newState'  => $this->stateManager->stateFor((int) $account->id, JmapObjectType::Email),
        ];
    }
}
