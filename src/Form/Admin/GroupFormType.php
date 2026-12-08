<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Entity\User\Group;
use App\Entity\User\User;
use App\Form\PasswordManagerIgnore;
use App\Repository\User\Group\GroupRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Oidc\OidcSettings;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creating and editing a group, under Admin → Team → Groups (#979).
 *
 * The members are a search field that adds each person as a chip (ui--chips),
 * so a group of forty does not mean a list of everybody on the install to
 * scroll through. A group that follows single sign-on shows its members as
 * chips that cannot be changed — the provider decides them, and a change here
 * would be undone at the person's next sign-in.
 */
final class GroupFormType extends AbstractType
{
    public function __construct(
        private readonly GroupRepository     $groups,
        private readonly OidcSettings        $oidcSettings,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $group = $options['data'] ?? null;
        $claim = $this->oidcSettings->current()->groupsClaim;

        $builder
            ->add('name', TextType::class, [
                'label'       => 'admin.groups.field.name',
                'constraints' => [new NotBlank(), new Length(max: Group::NAME_MAX_LENGTH)],
                'attr'        => ['autocomplete' => 'off', 'placeholder' => 'admin.groups.field.name_placeholder'] + PasswordManagerIgnore::ATTR,
            ])
            ->add('ssoValue', TextType::class, [
                'label'       => 'admin.groups.field.sso_value',
                // Which claim is read, named in the help, or a warning that
                // none is: a value typed here does nothing until Admin → SSO
                // says where to look for it.
                'help'        => '' === $claim ? 'admin.groups.field.sso_value_help_no_claim' : 'admin.groups.field.sso_value_help',
                'help_translation_parameters' => ['%claim%' => $claim],
                'required'    => false,
                'constraints' => [new Length(max: Group::SSO_VALUE_MAX_LENGTH)],
                'attr'        => ['autocomplete' => 'off'] + PasswordManagerIgnore::ATTR,
            ])
            ->add('members', EntityType::class, [
                'class'         => User::class,
                'label'         => 'admin.groups.field.members',
                'help'          => $group instanceof Group && true === $group->followsSso() ? 'admin.groups.field.members_sso_help' : null,
                'mapped'        => false,
                'multiple'      => true,
                'expanded'      => false,
                'required'      => false,
                'disabled'      => $group instanceof Group && true === $group->followsSso(),
                'data'          => $group instanceof Group ? $group->users() : [],
                'query_builder' => static fn (UserRepository $users): QueryBuilder => $users->createUndeletedQueryBuilder()
                    ->orderBy('LOWER(user.nameFirst)')
                    ->addOrderBy('LOWER(user.nameLast)'),
                'choice_label'  => static fn (User $user): string => $user->getName(),
                // The address travels with each option for the search and the
                // row under the name; see ui--chips.
                'choice_attr'   => static fn (User $user): array => ['data-data' => (string) json_encode(['email' => $user->email])],
                'choice_translation_domain' => false,
                'attr'          => ['placeholder' => 'admin.groups.field.members_placeholder'],
            ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->assertTheNameIsFree(...));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Group::class,
            'empty_data' => static fn (): Group => new Group(''),
        ]);
    }

    /**
     * One "Support", whatever its case — see GroupRepository::findOneByNameIgnoringCase().
     */
    private function assertTheNameIsFree(FormEvent $event): void
    {
        $form  = $event->getForm();
        $group = $form->getData();

        if (false === $group instanceof Group || '' === $group->name) {
            return;
        }

        $existing = $this->groups->findOneByNameIgnoringCase($group->name);

        if (null !== $existing && $existing !== $group) {
            $form->get('name')->addError(new FormError($this->translator->trans('admin.groups.error.name_taken')));
        }
    }
}
