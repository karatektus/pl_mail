<?php

declare(strict_types=1);

namespace App\Jmap\Method\Template;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Template\MailTemplate;
use App\Jmap\Mapper\TemplateMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Jmap\Protocol\Exception\MethodException;
use App\Service\Policy\PolicyResolver;
use App\Service\Template\OrganisationTemplates;

/**
 * "Template/get" — plMail extension, `urn:plmail:params:jmap:templates`.
 *
 * The user's templates as they are stored: name, subject and body, with the
 * variables still in them as `{{tokens}}`. This is the object a client lists
 * and edits. To put one into a message, call `Template/render` — it is the
 * only place the tokens are turned into values, and doing that client-side
 * would mean a second reading of the grammar and a third of the signature
 * rules.
 *
 * `ids: null` returns all of them. There is no Template/query: a user has a
 * few dozen, the client shows them as a tree it builds from `accountId` and
 * `folderId`, and filtering a list that size is not a server's job.
 */
final class TemplateGetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly MailTemplateRepository $templates,
        private readonly TemplateMapper         $mapper,
        private readonly OrganisationTemplates  $organisation,
        private readonly PolicyResolver         $policies,
    ) {
    }

    public function name(): string
    {
        return 'Template/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'Template');

        $properties = $this->requestedProperties($arguments['properties'] ?? null, TemplateMapper::TEMPLATE_PROPERTIES, 'Template');
        $ids        = $this->requestedIds($arguments['ids'] ?? null, $context);

        // The user's own while the Templates policy allows them, and those
        // the organisation wrote for them (#1059, #1070) either way — as the
        // web's picker offers them. Refused only with neither.
        $own          = $this->policies->allows($context->user, PolicyKey::Templates);
        $organisation = [];

        foreach ($this->organisation->for($context->user) as $group) {
            array_push($organisation, ...$group->templates);
        }

        if (false === $own && [] === $organisation) {
            throw new MethodException('forbidden', 'Templates are switched off for this user.');
        }

        $objects = array_map(
            fn (MailTemplate $template): array => $this->mapper->template($template),
            [...($own ? $this->templates->findForUser($context->user) : []), ...$organisation],
        );

        return ['state' => $this->mapper->state($objects)] + $this->select($objects, $ids, $properties);
    }
}
