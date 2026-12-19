<?php

declare(strict_types=1);

namespace App\Service\Template;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Template\SignaturePreset;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Template\SignaturePreset\SignaturePresetRepository;
use App\Repository\User\Group\GroupRepository;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * An organisation's signature presets (#1060): which one is a person's, and
 * what it says for them.
 *
 * WHICH ONE. A preset for one of the person's groups beats the one for
 * everyone; among several groups the first by name wins — the order the
 * person's groups are listed in everywhere else. While team features are off
 * nobody has one, and nothing is deleted.
 *
 * DEFAULT OR FIXED. With the policy "Edit signature" on, a preset is what a
 * person signs with where they set nothing themselves (SignatureProvider
 * falls back to it). With it off, the preset is fixed: it replaces their own
 * signatures, and the composer says the admin set it.
 *
 * FILLING IN. `{name}`, `{email}`, `{title}` and `{phone}` become the
 * person's name, the address the mail goes out from, and the job title and
 * phone number on their profile — escaped, since the preset is HTML. One that
 * is empty leaves nothing, and a line left with nothing on it but the
 * placeholder's punctuation is the admin's to word around.
 */
final class SignaturePresets implements ResetInterface
{
    public const array PLACEHOLDERS = ['{name}', '{email}', '{title}', '{phone}'];

    /** @var list<SignaturePreset>|null */
    private ?array $all = null;

    /** @var array<int, SignaturePreset|null> */
    private array $of = [];

    public function __construct(
        private readonly SignaturePresetRepository $presets,
        private readonly GroupRepository           $groups,
        private readonly InstanceSwitches          $switches,
        private readonly PolicyResolver            $policies,
        private readonly EntityManagerInterface    $em,
    ) {
    }

    /** The preset that is this person's, if any. */
    public function for(User $user): ?SignaturePreset
    {
        if (false === $this->switches->teamFeatures()) {
            return null;
        }

        $key = (int) $user->id;

        if (true === array_key_exists($key, $this->of)) {
            return $this->of[$key];
        }

        $all = $this->all();

        if ([] === $all) {
            return $this->of[$key] = null;
        }

        $byGroup  = [];
        $everyone = null;

        foreach ($all as $preset) {
            if (null === $preset->group) {
                $everyone ??= $preset;
            } else {
                $byGroup[(int) $preset->group->id] = $preset;
            }
        }

        foreach ($this->groups->findForUser($user) as $group) {
            if (true === isset($byGroup[(int) $group->id])) {
                return $this->of[$key] = $byGroup[(int) $group->id];
            }
        }

        return $this->of[$key] = $everyone;
    }

    /** Whether this person signs with their preset whatever they set: one applies and they may not edit. */
    public function isFixed(User $user): bool
    {
        return null !== $this->for($user) && false === $this->policies->allows($user, PolicyKey::Signature);
    }

    /** The person's preset filled in for one sending address, or null without one. */
    public function htmlFor(User $user, ?string $address): ?string
    {
        $preset = $this->for($user);

        return null === $preset ? null : $this->fill($preset->body, $user, $address);
    }

    /** A preset's body with the placeholders filled in for one person and address. */
    public function fill(string $body, User $user, ?string $address): string
    {
        $values = [
            trim(sprintf('%s %s', $user->nameFirst ?? '', $user->nameLast ?? '')),
            $address ?? $user->email ?? '',
            $user->jobTitle ?? '',
            $user->phone ?? '',
        ];

        return str_replace(
            self::PLACEHOLDERS,
            array_map(static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $values),
            $body,
        );
    }

    /**
     * Every preset by audience key — `everyone` or `group:<id>` — for the
     * admin page.
     *
     * @return array<string, SignaturePreset>
     */
    public function byAudience(): array
    {
        $result = [];

        foreach ($this->all() as $preset) {
            $result[null === $preset->group ? OrganisationTemplates::PLACE_EVERYONE : sprintf('group:%d', $preset->group->id)] ??= $preset;
        }

        return $result;
    }

    /**
     * Set the preset for everyone (null) or a group; an empty body removes it.
     * The caller has already sanitised the body.
     */
    public function save(?Group $group, string $body): void
    {
        $preset = $this->presets->findForAudience($group);

        if ('' === trim(strip_tags($body, '<img>'))) {
            if (null !== $preset) {
                $this->em->remove($preset);
            }
        } else {
            if (null === $preset) {
                $preset        = new SignaturePreset();
                $preset->group = $group;
                $this->em->persist($preset);
            }

            $preset->body = $body;
        }

        $this->em->flush();
        $this->reset();
    }

    public function reset(): void
    {
        $this->all = null;
        $this->of  = [];
    }

    /** @return list<SignaturePreset> */
    private function all(): array
    {
        return $this->all ??= $this->presets->findAllWithGroups();
    }
}
