<?php

declare(strict_types=1);

namespace App\Domain\Enum\Policy;

/**
 * Where a person's value for a policy came from (#596): the line under it on
 * the Policies page and the user's edit page, "Off · from group Interns".
 */
enum PolicySource: string
{
    /** Nobody chose anything: the built-in value. */
    case Default = 'default';

    /** The value an administrator chose for everyone. */
    case Everyone = 'everyone';

    /** One of the person's groups, or the most permissive of several. */
    case Group = 'group';

    /** A value set for this person alone. */
    case User = 'user';

    /** `admin.policies.source.<value>` — the explanation on the page. */
    public function labelKey(): string
    {
        return 'admin.policies.source.' . $this->value;
    }
}
