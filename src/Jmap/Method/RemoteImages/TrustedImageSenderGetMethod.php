<?php

declare(strict_types=1);

namespace App\Jmap\Method\RemoteImages;

use App\Jmap\Mapper\TrustedImageSenderMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;

/**
 * "TrustedImageSender/get" (`urn:plmail:params:jmap:remoteimages`): the senders
 * whose remote images a user always sees, the list the web's "Always show
 * images from this sender" writes to (pl_mail_android#57). Per user, like
 * NotificationSettings: the person whose address an image request leaks is the
 * reader, whichever account the mail came to.
 */
final class TrustedImageSenderGetMethod implements JmapMethod
{
    public function __construct(private readonly TrustedImageSenderMapper $mapper)
    {
    }

    public function name(): string
    {
        return 'TrustedImageSender/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException(
                'invalidArguments',
                'Trusted image senders are per user, not per account; "accountId" is not accepted.',
            );
        }

        $ids = $arguments['ids'] ?? null;

        if (null !== $ids && false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array or null.');
        }

        $all = $this->mapper->all($context->user);

        if (null === $ids) {
            return ['state' => $this->mapper->state($context->user), 'list' => $all, 'notFound' => []];
        }

        $byId     = array_column($all, null, 'id');
        $list     = [];
        $notFound = [];

        foreach ($ids as $id) {
            $id = $context->resolveId((string) $id) ?? (string) $id;

            if (true === isset($byId[$id])) {
                $list[] = $byId[$id];
            } else {
                $notFound[] = $id;
            }
        }

        return ['state' => $this->mapper->state($context->user), 'list' => $list, 'notFound' => $notFound];
    }
}
