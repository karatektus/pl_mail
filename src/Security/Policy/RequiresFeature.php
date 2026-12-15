<?php

declare(strict_types=1);

namespace App\Security\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use Attribute;

/**
 * Marks a controller, an action or a JMAP method as part of a feature an
 * administrator can switch off (#596).
 *
 * One attribute for both doors, read by FeaturePolicySubscriber for HTTP and
 * by JmapProcessor for JMAP, so "refused by the server, not only hidden" is
 * a line on the class rather than a check each action has to remember. On a
 * class it covers every action in it; on an action, only that one.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class RequiresFeature
{
    public function __construct(public PolicyKey $feature)
    {
    }
}
