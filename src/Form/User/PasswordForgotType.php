<?php

declare(strict_types=1);

namespace App\Form\User;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

/** "Forgot password?" (#97): the address to send a reset link to. */
final class PasswordForgotType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            'label'       => 'password_reset.forgot.email',
            'constraints' => [new NotBlank(), new Email()],
            'attr'        => ['autocomplete' => 'email', 'autofocus' => true, 'placeholder' => 'you@example.com'],
        ]);
    }
}
