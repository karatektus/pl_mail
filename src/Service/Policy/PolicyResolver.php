<?php

declare(strict_types=1);

namespace App\Service\Policy;

use App\Domain\DTO\Policy\EffectivePolicies;
use App\Domain\DTO\Policy\EffectiveValue;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Enum\Policy\PolicySource;
use App\Entity\User\User;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What each policy comes to for a person (#596), and the one place that
 * decides it.
 *
 * The order is the issue's: the value for everyone, then the person's groups,
 * then a value set for the person alone, each replacing the one before. Among
 * several groups the most permissive wins, because a group is something a
 * person is given — being put in Interns as well as Support should not take
 * away what Support allows. To restrict one member of a permissive group, set
 * the value for that person.
 *
 * While team features are off every policy is at its default, whatever is
 * stored, so the switch pauses them all without deleting anything.
 *
 * Cached per person: a page asks about several features (the settings tree
 * alone asks about eight) and each answer would otherwise be a query. One
 * query per person (PolicySettingRepository::findApplyingTo()), kept until
 * reset(), which the kernel calls between requests and PolicyEditor calls
 * after it writes so the page that saved shows the new value, or for at most
 * MAX_AGE seconds. The second limit is for the
 * processes that never see a request end: the IMAP supervisor runs rules on
 * new mail for days, and a policy switched off on Monday should not still be
 * filing mail on Friday.
 */
final class PolicyResolver implements ResetInterface
{
    private const int MAX_AGE = 30;

    private int $loadedAt = 0;

    /** @var array<int, EffectivePolicies> */
    private array $resolved = [];

    public function __construct(
        private readonly PolicySettingRepository $repository,
    ) {
    }

    public function for(User $user): EffectivePolicies
    {
        if (time() - $this->loadedAt > self::MAX_AGE) {
            $this->reset();
            $this->loadedAt = time();
        }

        if (null !== $user->id && true === isset($this->resolved[$user->id])) {
            return $this->resolved[$user->id];
        }

        $policies = $this->resolve($user);

        if (null !== $user->id) {
            $this->resolved[$user->id] = $policies;
        }

        return $policies;
    }

    /** Whether a feature switch is on for this person: the question most callers have. */
    public function allows(User $user, PolicyKey $feature): bool
    {
        return $this->for($user)->allows($feature);
    }

    public function reset(): void
    {
        $this->resolved = [];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function resolve(User $user): EffectivePolicies
    {
        $everyone = [];
        $byGroup  = [];
        $own      = [];

        // Only the rows that apply: the repository leaves out other people's
        // values, groups the person is not in, and everything while team
        // features are off — which is how the switch pauses every policy.
        foreach (null === $user->id ? [] : $this->repository->findApplyingTo($user) as $setting) {
            $key = $setting->key->value;

            if (true === $setting->isForEveryone()) {
                $everyone[$key] = $setting->value;
            } elseif (null !== $setting->group) {
                $byGroup[$key][$setting->group->name] = $setting->value;
            } else {
                $own[$key] = $setting->value;
            }
        }

        $values = [];

        foreach (PolicyKey::cases() as $key) {
            $values[$key->value] = $this->decide($key, $user, $everyone, $byGroup, $own);
        }

        return new EffectivePolicies($values);
    }

    /**
     * @param array<string, string>                $everyone
     * @param array<string, array<string, string>> $byGroup  key => group name => value
     * @param array<string, string>                $own
     */
    private function decide(PolicyKey $key, User $user, array $everyone, array $byGroup, array $own): EffectiveValue
    {
        if (true === $key->isOverridable() && true === isset($own[$key->value])) {
            return new EffectiveValue($key, $own[$key->value], PolicySource::User, [$user->getName()]);
        }

        if (true === $key->isOverridable() && true === isset($byGroup[$key->value])) {
            $groups = $byGroup[$key->value];
            $best   = null;

            foreach ($groups as $value) {
                if (null === $best || $key->rank($value) > $key->rank($best)) {
                    $best = $value;
                }
            }

            $names = array_map(strval(...), array_keys($groups));
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);

            return new EffectiveValue($key, (string) $best, PolicySource::Group, $names);
        }

        if (true === isset($everyone[$key->value])) {
            return new EffectiveValue($key, $everyone[$key->value], PolicySource::Everyone);
        }

        return new EffectiveValue($key, $key->defaultValue(), PolicySource::Default);
    }
}
