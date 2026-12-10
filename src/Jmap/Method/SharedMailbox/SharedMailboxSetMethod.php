<?php

declare(strict_types=1);

namespace App\Jmap\Method\SharedMailbox;

use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;

/**
 * "SharedMailbox/set" — plMail extension (#1078). Updates only: a share is
 * given and taken by an administrator, so there is nothing to create or
 * destroy here. Each update changes the person's own row and nothing of the
 * mailbox's; see SharedMailboxSettings for the rules, which are the web's.
 */
final class SharedMailboxSetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly SharedMailboxSettings $settings,
    ) {
    }

    public function name(): string
    {
        return 'SharedMailbox/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'SharedMailbox');

        foreach (['create', 'destroy'] as $unsupported) {
            if (null !== ($arguments[$unsupported] ?? null) && [] !== $arguments[$unsupported]) {
                throw new MethodException('invalidArguments', sprintf('SharedMailbox/set does not support "%s": an administrator shares mailboxes.', $unsupported));
            }
        }

        $update = $arguments['update'] ?? [];

        if (false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        $oldState   = $this->settings->state($this->settings->objects($context->user));
        $updated    = [];
        $notUpdated = [];
        $positions  = [];

        foreach ($update as $id => $patch) {
            $id = (string) $id;

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];

                continue;
            }

            try {
                $this->settings->apply($context->user, $id, $patch, $positions);
                $updated[$id] = null;
            } catch (MethodException $error) {
                $notUpdated[$id] = $error->toError();
            }
        }

        $this->settings->arrange($context->user, $positions);

        return [
            'oldState'     => $oldState,
            'newState'     => $this->settings->state($this->settings->objects($context->user)),
            'created'      => new \stdClass(),
            'notCreated'   => new \stdClass(),
            'updated'      => $this->map($updated),
            'notUpdated'   => $this->map($notUpdated),
            'destroyed'    => [],
            'notDestroyed' => new \stdClass(),
        ];
    }
}
