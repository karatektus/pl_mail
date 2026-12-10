<?php

declare(strict_types=1);

namespace App\Jmap\Method\SharedMailbox;

use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\JmapContext;

/**
 * "SharedMailbox/get" — plMail extension, `urn:plmail:params:jmap:shared-mailbox`
 * (#1078). The person's own settings for each mailbox shared with them: what
 * they call it, its colour for them, whether they put it away, its place in
 * their list and their unified inboxes, and the name and signature they send
 * with from it. Per user, like Template/get: no `accountId` argument; an
 * object's id is the shared mailbox's account id. `ids: null` returns all.
 */
final class SharedMailboxGetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly SharedMailboxSettings $settings,
    ) {
    }

    public function name(): string
    {
        return 'SharedMailbox/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'SharedMailbox');

        $properties = $this->requestedProperties($arguments['properties'] ?? null, SharedMailboxSettings::PROPERTIES, 'SharedMailbox');
        $ids        = $this->requestedIds($arguments['ids'] ?? null, $context);
        $objects    = $this->settings->objects($context->user);

        return ['state' => $this->settings->state($objects)] + $this->select($objects, $ids, $properties);
    }
}
