<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\Group;
use App\Entity\User\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A group's or one person's own value for one policy (#596), in the modal the
 * "+" of a row opens.
 *
 * The owner is one select over groups and people, as "g:12" and "u:7", rather
 * than two fields of which exactly one must be filled: a value is for one of
 * them, and one select cannot be filled in twice.
 */
final class PolicyOverrideType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var PolicyKey $key */
        $key = $options['key'];

        /** @var list<Group> $groups */
        $groups = $options['groups'];

        /** @var list<User> $users */
        $users = $options['users'];

        $who = [];

        foreach ($groups as $group) {
            $who[$this->translator->trans('admin.policies.override.groups')][$group->name] = 'g:' . $group->id;
        }

        foreach ($users as $user) {
            $who[$this->translator->trans('admin.policies.override.people')][sprintf('%s · %s', $user->getName(), $user->email)] = 'u:' . $user->id;
        }

        $values = [];

        foreach ($key->choices() as $value) {
            $values[$this->translator->trans($key->valueLabelKey($value), ['%count%' => (int) $value])] = $value;
        }

        $builder
            ->add('who', ChoiceType::class, [
                'label'                     => 'admin.policies.override.who',
                'choices'                   => $who,
                'choice_translation_domain' => false,
            ])
            ->add('value', ChoiceType::class, [
                'label'                     => $key->labelKey(),
                'choices'                   => $values,
                'choice_translation_domain' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['key', 'groups', 'users']);
        $resolver->setAllowedTypes('key', PolicyKey::class);
        $resolver->setAllowedTypes('groups', 'array');
        $resolver->setAllowedTypes('users', 'array');
        $resolver->setDefaults(['csrf_token_id' => 'admin-policy-override']);
    }
}
