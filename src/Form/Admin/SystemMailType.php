<?php

declare(strict_types=1);

namespace App\Form\Admin;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Admin → System mail (#97): which mailbox and address plMail's own mail goes
 * out from. One choice per address, grouped by mailbox, valued
 * "<account id>:<address>"; empty is no sender.
 */
final class SystemMailType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('sender', ChoiceType::class, [
            'label'                     => 'admin.system_mail.field.sender',
            'help'                      => 'admin.system_mail.field.sender_help',
            'choices'                   => $options['senders'],
            'required'                  => false,
            'placeholder'               => 'admin.system_mail.none',
            'choice_translation_domain' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['senders' => []]);
        $resolver->setAllowedTypes('senders', 'array');
    }
}
