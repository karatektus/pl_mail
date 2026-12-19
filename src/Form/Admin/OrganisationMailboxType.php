<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Entity\Mail\OrganisationSignIn;
use App\Form\PasswordManagerIgnore;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/** A managed mailbox through an organisation sign-in (#1084): which sign-in, which address. */
final class OrganisationMailboxType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('signIn', EntityType::class, [
                'class'        => OrganisationSignIn::class,
                'choices'      => $options['sign_ins'],
                'choice_label' => static fn (OrganisationSignIn $signIn): string => $signIn->name,
                'choice_translation_domain' => false,
                'label'        => 'admin.users.mailboxes.organisation.sign_in',
                'constraints'  => [new NotNull()],
            ])
            ->add('address', EmailType::class, [
                'label'       => 'admin.users.mailboxes.organisation.address',
                'help'        => 'admin.users.mailboxes.organisation.address_help',
                'constraints' => [new NotBlank(), new Email()],
                'attr'        => ['autocomplete' => 'off', 'placeholder' => 'support@example.com'] + PasswordManagerIgnore::ATTR,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('sign_ins');
        $resolver->setAllowedTypes('sign_ins', 'array');
    }
}
