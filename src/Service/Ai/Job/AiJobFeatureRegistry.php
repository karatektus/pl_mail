<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\Interface\AiJobFeatureInterface;
use App\Entity\User\User;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every AI feature an app can ask for (#946), by name.
 *
 * Built from the tagged interface, so a new feature is a new class and
 * nothing here changes (CODESTYLE 5.5).
 */
final readonly class AiJobFeatureRegistry
{
    /** @var array<string, AiJobFeatureInterface> */
    private array $features;

    /** @param iterable<AiJobFeatureInterface> $features */
    public function __construct(
        #[AutowireIterator('app.ai_job_feature')]
        iterable $features,
    ) {
        $byName = [];

        foreach ($features as $feature) {
            $byName[$feature->name()] = $feature;
        }

        ksort($byName);

        $this->features = $byName;
    }

    public function get(string $name): ?AiJobFeatureInterface
    {
        return $this->features[$name] ?? null;
    }

    /**
     * The Session capability's `features`: what this person may ask for, and
     * nothing for what they may not.
     *
     * @return array<string, array<string, mixed>|\stdClass>
     */
    public function capabilitiesFor(User $user): array
    {
        $out = [];

        foreach ($this->features as $name => $feature) {
            $capability = $feature->capability($user);

            if (null !== $capability) {
                $out[$name] = [] === $capability ? new \stdClass() : $capability;
            }
        }

        return $out;
    }
}
