<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Form\PasswordManagerIgnore;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

/** The address an organisation sign-in is tried against (#1083). */
final class OrganisationSignInTestType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('address', EmailType::class, [
            'label'       => 'admin.sign_ins.test.address',
            'help'        => 'admin.sign_ins.test.address_help',
            'constraints' => [new NotBlank(), new Email()],
            'attr'        => ['autocomplete' => 'off', 'placeholder' => 'support@example.com'] + PasswordManagerIgnore::ATTR,
        ]);
    }
}
