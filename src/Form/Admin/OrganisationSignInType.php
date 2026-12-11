<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\OrganisationSignIn;
use App\Form\PasswordManagerIgnore;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * An organisation sign-in (#1083), with the fields its provider needs.
 *
 * Unmapped: the secret is never drawn back into the form, and a blank one on
 * an edit keeps what is stored — OrganisationSignInController applies it.
 */
final class OrganisationSignInType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var MailProvider $provider */
        $provider = $options['provider'];
        $isNew    = $options['is_new'];
        $quiet    = ['autocomplete' => 'off'] + PasswordManagerIgnore::ATTR;

        $builder->add('name', TextType::class, [
            'label'       => 'admin.sign_ins.field.name',
            'help'        => 'admin.sign_ins.field.name_help',
            'constraints' => [new NotBlank(), new Length(max: OrganisationSignIn::NAME_MAX_LENGTH)],
            'attr'        => ['placeholder' => 'admin.sign_ins.field.name_placeholder'] + $quiet,
        ]);

        if (MailProvider::Microsoft === $provider) {
            $builder
                ->add('tenant', TextType::class, [
                    'label'       => 'admin.sign_ins.field.tenant',
                    'help'        => 'admin.sign_ins.field.tenant_help',
                    'constraints' => [new NotBlank(), new Length(max: 255)],
                    'attr'        => $quiet,
                ])
                ->add('clientId', TextType::class, [
                    'label'       => 'admin.sign_ins.field.client_id',
                    'constraints' => [new NotBlank(), new Length(max: 255)],
                    'attr'        => $quiet,
                ])
                ->add('secret', PasswordType::class, [
                    'label'       => 'admin.sign_ins.field.secret',
                    'help'        => true === $isNew ? null : 'admin.sign_ins.field.keep_help',
                    'required'    => $isNew,
                    'constraints' => true === $isNew ? [new NotBlank()] : [],
                    'attr'        => $quiet,
                ]);
        } else {
            $builder->add('secret', TextareaType::class, [
                'label'       => 'admin.sign_ins.field.key',
                'help'        => true === $isNew ? 'admin.sign_ins.field.key_help' : 'admin.sign_ins.field.keep_help',
                'required'    => $isNew,
                'constraints' => true === $isNew ? [new NotBlank()] : [],
                'attr'        => ['rows' => 6, 'class' => 'font-mono text-xs', 'placeholder' => '{"type": "service_account", …}'] + $quiet,
            ]);
        }

        // Google only: a Microsoft token says itself which permissions the
        // app holds (OrganisationTokens::microsoftRoles()).
        if (MailProvider::Google === $provider) {
            $builder->add('collections', CheckboxType::class, [
                'label'    => 'admin.sign_ins.field.collections',
                'help'     => 'admin.sign_ins.field.collections_help_google',
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['provider', 'is_new']);
        $resolver->setAllowedTypes('provider', MailProvider::class);
        $resolver->setAllowedTypes('is_new', 'bool');
    }
}
