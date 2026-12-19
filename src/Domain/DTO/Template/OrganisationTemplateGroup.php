<?php

declare(strict_types=1);

namespace App\Domain\DTO\Template;

use App\Entity\Template\MailTemplate;
use App\Entity\User\Group;
use App\Service\Template\OrganisationTemplates;

/**
 * The organisation templates for one audience (#1059): everyone, when
 * `group` is null, or one group.
 */
final readonly class OrganisationTemplateGroup
{
    /**
     * @param list<MailTemplate> $templates
     */
    public function __construct(
        public ?Group $group,
        public array  $templates,
    ) {
    }

    /** `everyone` or `group:<id>`, as the admin editor's "For" field names it. */
    public function key(): string
    {
        return null === $this->group ? OrganisationTemplates::PLACE_EVERYONE : sprintf('group:%d', $this->group->id);
    }
}
