<?php

declare(strict_types=1);

namespace App\Form;

use App\Domain\Enum\Account\IncomingProtocol;
use App\Domain\Enum\Account\Pop3DeleteMode;
use App\Domain\Helper\MailServerHost;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Gmail\GmailCollection;
use App\Service\Mail\AccountServiceName;
use App\Service\Mail\MailPresetProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Url;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AccountType extends AbstractType
{
    public function __construct(
        private readonly MailPresetProvider $presetProvider,
        private readonly TranslatorInterface $translator,
        private readonly GmailCollection $gmailCollection,
        private readonly Security $security,
        private readonly AccountServiceName $serviceName,
    )
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('preset', ChoiceType::class, [
                'mapped'      => false,
                'required'    => false,
                'label'       => 'account.form.preset.label',
                'placeholder' => 'account.form.preset.placeholder',
                'choices'     => $this->presetProvider->choices(),
                'autocomplete' => true,
                // A preset is a starting point, not a commitment: the clear
                // button takes it back, and the controller's apply() then
                // offers every protocol again and drops the preset's note.
                // Without it a chosen preset could only be swapped for
                // another, never undone.
                'tom_select_options' => [
                    'plugins' => [
                        'clear_button' => ['title' => $this->translator->trans('account.form.preset.clear')],
                    ],
                ],
                'attr' => [
                    'class'                             => 'form-select',
                    'data-settings--imap-preset-target' => 'select',
                    'data-action'                       => 'change->settings--imap-preset#apply',
                    'data-presets'                      => json_encode($this->presetProvider->toClientArray(), JSON_THROW_ON_ERROR),
                ],
            ])
            // Fixed once the account exists (#666). Changing it renamed
            // nothing: the address the account is shown and sends as is its
            // primary alias, made from this field when the account was added,
            // and the edit left that alias as it was. What people wanted was a
            // different name, which is the nickname (Settings → Accounts).
            // Disabled, so a submitted value is ignored, not merely hidden.
            ->add('email', TextType::class, [
                'attr' => [
                    'placeholder' => 'you@example.com',
                    'class' => 'form-input',
                ] + PasswordManagerIgnore::ATTR,
                'label'    => 'account.form.email',
                'disabled' => $options['address_locked'],
                'help'     => true === $options['address_locked'] ? 'account.form.email_locked' : null,
            ])
            ->add('username', TextType::class, [
                'attr' => [
                    'placeholder'                       => 'you@example.com',
                    'class'                             => 'form-input',
                    'autocomplete'                      => 'email',
                    'data-settings--imap-preset-target' => 'username',
                    'data-action'                       => 'change->settings--imap-preset#detect blur->settings--imap-preset#detect',
                ] + PasswordManagerIgnore::ATTR,
                'label'       => 'Email address',
                'constraints' => [new NotBlank()],
            ])
            ->add('password', SecretType::class, [
                'attr' => [
                    'placeholder' => '••••••••',
                    'class' => 'form-input',
                ],
                'label' => 'Password',
                'required' => $options['require_password'],
            ])
            // ── Which protocol the incoming half speaks ────────────────────
            // Above the host fields, because it decides what they are called
            // and what port they start on. Not mapped to a setting but to the
            // column itself: this is what every syncer branches on.
            //
            // The choices are plain radios rather than a dropdown. There are
            // three, they are mutually exclusive, and the ones that are not
            // the default are the whole reason somebody opens this form.
            ->add('incomingProtocol', ChoiceType::class, [
                'choices'  => [
                    'account.form.protocol.imap' => IncomingProtocol::Imap,
                    'account.form.protocol.pop3' => IncomingProtocol::Pop3,
                    'account.form.protocol.jmap' => IncomingProtocol::Jmap,
                ],
                'choice_value' => static fn (?IncomingProtocol $protocol): string => $protocol->value ?? '',
                'expanded'     => true,
                'multiple'     => false,
                'required'     => true,
                // No radio checked and none submitted reads as IMAP, which is
                // what the column's default says an account without an answer
                // is. A string, because ChoiceType casts empty_data to one
                // before matching it against the choice values.
                'empty_data'   => IncomingProtocol::Imap->value,
                'label'        => 'account.form.protocol.label',
                'help'         => 'account.form.protocol.help',
                'attr'         => [
                    'class'       => 'form-radio-group',
                    'data-action' => 'change->settings--imap-preset#protocolChanged',
                ],
            ])
            ->add('pop3DeleteMode', ChoiceType::class, [
                // Rendered only for a POP3 account; the template hides it for
                // an IMAP one. Kept on the form either way so a submitted form
                // — which includes hidden fields — round-trips without
                // resetting a choice the user made before switching protocol.
                // Keep first: it is the default, and the one that cannot
                // lose mail.
                'choices' => [
                    'account.form.pop3.keep_on_server'  => Pop3DeleteMode::Keep,
                    'account.form.pop3.delete_on_fetch' => Pop3DeleteMode::Delete,
                ],
                'choice_value' => static fn (?Pop3DeleteMode $mode): string => $mode->value ?? '',
                'mapped'       => false,
                // Required, so no empty option is drawn above the two; a form
                // submitted without the field reads as Keep.
                'required'     => true,
                'empty_data'   => Pop3DeleteMode::Keep->value,
                'label'        => 'account.form.pop3.delete_label',
                'help'         => 'account.form.pop3.delete_help',
                'attr'         => ['class' => 'form-select'],
            ])
            ->add('labelsAsKeywords', ChoiceType::class, [
                // IMAP only; hidden like pop3DeleteMode for the other two and
                // kept on the form for the same reason. Asked when the account
                // is added (#221, Adrian), so nobody has to find the switch in
                // the account's folders to have their labels on the server.
                // Only in plMail first: the default, and what an account that
                // never answered has always had.
                'choices' => [
                    'account.form.imap.labels_local'    => 'local',
                    'account.form.imap.labels_keywords' => 'keywords',
                ],
                'mapped'     => false,
                'expanded'   => true,
                'required'   => true,
                'empty_data' => 'local',
                'label'      => 'account.form.imap.labels_label',
                'help'       => 'account.form.imap.labels_help',
                'attr'       => ['class' => 'form-radio-group'],
            ])
            ->add('jmapSessionUrl', UrlType::class, [
                // Rendered only for a JMAP account, like pop3DeleteMode for a
                // POP3 one. Mapped to the virtual property, which keeps it in
                // the settings bag: blank — nearly always — means the session
                // is found at the well-known path on the host above.
                'required'         => false,
                'default_protocol' => 'https',
                'label'            => 'account.form.jmap.session_url',
                'help'             => 'account.form.jmap.session_url_help',
                'attr'             => [
                    'placeholder' => 'https://mail.example.com/jmap/session',
                    'class'       => 'form-input',
                ] + PasswordManagerIgnore::ATTR,
                'constraints'      => [new Url(protocols: ['https'], requireTld: false)],
            ])
            ->add('jmapTokenAuth', CheckboxType::class, [
                'required' => false,
                'label'    => 'account.form.jmap.token_auth',
                'help'     => 'account.form.jmap.token_auth_help',
            ])
            ->add('imapHost', TextType::class, [
                'attr' => [
                    'placeholder' => 'imap.example.com',
                    'class' => 'form-input',
                ] + PasswordManagerIgnore::ATTR,
                'label' => 'IMAP host',
                // Not NotBlank (#628): required only while receiving is
                // switched on. See requiredWhile().
                'required'    => false,
                'constraints' => [self::requiredWhile('receiving', 'account.incoming_required'), self::hostConstraint()],
            ])
            ->add('imapPort', IntegerType::class, [
                'attr' => [
                    // IMAP's; the Stimulus controller swaps in 995 when POP3
                    // is chosen. A POP3 server that wants 110 is typed in.
                    'placeholder' => '993',
                    'class'       => 'form-input',
                ],
                'label' => 'account.form.port',
                'required'    => false,
                'constraints' => [self::requiredWhile('receiving', 'account.port_required'), new Range(min: 1, max: 65535)],
            ])
            ->add('imapEncryption', ChoiceType::class, [
                'choices' => [
                    'SSL / TLS' => 'ssl',
                    'STARTTLS' => 'starttls',
                    'None' => 'none',
                ],
                'attr' => ['class' => 'form-select'],
                'label' => 'Encryption',
            ])
            ->add('smtpHost', TextType::class, [
                'required' => false,
                'attr' => [
                    'placeholder' => 'smtp.example.com',
                    'class' => 'form-input',
                ] + PasswordManagerIgnore::ATTR,
                'label' => 'SMTP host',
                'constraints' => [self::requiredWhile('sending', 'account.smtp_required'), self::hostConstraint()],
            ])
            ->add('smtpPort', IntegerType::class, [
                'required' => false,
                'attr' => [
                    'placeholder' => '587',
                    'class' => 'form-input',
                ],
                'label' => 'SMTP port',
                'constraints' => [new Range(min: 1, max: 65535)],
            ])
            ->add('smtpEncryption', ChoiceType::class, [
                'required' => false,
                'choices' => [
                    'STARTTLS' => 'starttls',
                    'SSL / TLS' => 'ssl',
                    'None' => 'none',
                ],
                'attr' => [
                    'class' => 'form-select',
                    ],
                'label' => 'SMTP encryption',
            ])
            // ── A second sign-in, for sending ──────────────────────────────
            // A box and two fields, and the box is the one that decides. A
            // server that wants a different username or password to send is
            // rare, so the form shows one sign-in and a button; the button
            // ticks this box and reveals a sending username and password (see
            // settings--smtp-password and account/_fields.html.twig). Either
            // left blank is the account's own (#660 added the username; the
            // password came with #42).
            //
            // Still named for the password it was added for: renaming it
            // would change what the connection test posts for no reader's
            // benefit.
            //
            // The box is what is believed, not the fields. A password manager
            // will fill a password input it can find whether or not it is on
            // screen, and a blank field on the edit form means "keep what is
            // stored" — so neither "has a value" nor "is blank" says whether
            // this account is meant to have a second password. The box does.
            ->add('separateSmtpPassword', CheckboxType::class, [
                'mapped'   => false,
                'required' => false,
                'label'    => 'account.form.smtp.separate',
            ])
            // Not required, and blank means the account's username: a relay
            // that only wants its own password needs nothing typed twice.
            // Kept out of password managers' reach like the username above —
            // one would fill it with the mailbox's address.
            ->add('smtpUsername', TextType::class, [
                'attr' => [
                    'class'        => 'form-input',
                    'autocomplete' => 'off',
                ] + PasswordManagerIgnore::ATTR,
                'label'    => 'account.form.smtp.username',
                'required' => false,
            ])
            ->add('smtpPassword', SecretType::class, [
                'attr' => [
                    'placeholder'  => '••••••••',
                    'class'        => 'form-input',
                ],
                'label'        => 'account.form.smtp.password',
                'required'     => false,
            ]);

        // ── Receive, send, or both (#628) ──────────────────────────────────
        // An explicit choice, drawn as a switch on the Incoming and the
        // Outgoing heading; switched off, the section's fields fold away.
        // Not mapped: on an account that exists, switching goes through
        // AccountServiceSwitch, which the edit action calls with these
        // values, because switching sending off can move the primary and
        // switching receiving off hands back push. Only a new account, which
        // has nothing to follow from yet, takes them straight onto its
        // columns — below.
        //
        // Both on for a new account. The server fields are required only for
        // a half that is on (requiredWhile()), and one half has to stay on.
        $builder
            ->add('receiving', CheckboxType::class, [
                'mapped'   => false,
                'required' => false,
                'label'    => 'settings.accounts.services.mail',
            ])
            ->add('sending', CheckboxType::class, [
                'mapped'      => false,
                'required'    => false,
                'label'       => 'settings.accounts.services.send',
                'constraints' => [new Callback(static function (mixed $sending, ExecutionContextInterface $context): void {
                    if (true !== $sending && true !== $context->getRoot()->get('receiving')->getData()) {
                        $context->buildViolation('account.services_none')->addViolation();
                    }
                })],
            ]);

        $builder->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event): void {
            $account = $event->getData();

            if ($account instanceof Account) {
                $event->getForm()->get('receiving')->setData($account->mailEnabled);
                $event->getForm()->get('sending')->setData($account->sendEnabled);
            }
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $account = $event->getData();

            if (false === $account instanceof Account || null !== $account->id) {
                return;
            }

            $account->mailEnabled = true === $event->getForm()->get('receiving')->getData();
            $account->sendEnabled = true === $event->getForm()->get('sending')->getData();
        });

        // Not when an administrator sets a mailbox up for somebody (#988):
        // the choices would be the administrator's own accounts.
        if (false === $options['for_other_user']) {
            $this->addGmailCollection($builder);
        }

        // ── The POP3 delete mode: a form field, a jsonb setting ────────────
        // Not a column, so it cannot be mapped. The value lives in the
        // account's settings bag behind Account::$pop3DeleteMode, and this is
        // the one writer. Filled from the entity on the way in and written
        // back on the way out, so the form and the bag never disagree about
        // which of the two the user last chose.
        $builder->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event): void {
            $account = $event->getData();

            if ($account instanceof Account) {
                $event->getForm()->get('pop3DeleteMode')->setData($account->pop3DeleteMode);
                $event->getForm()->get('labelsAsKeywords')->setData(true === $account->labelsAsKeywords ? 'keywords' : 'local');
            }
        });

        // Labels as keywords: the same bag, the same one writer. The account's
        // own getter answers false off plain IMAP, so a POP3 or JMAP account
        // that carries the field's value back is not changed by it.
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $account = $event->getData();

            if ($account instanceof Account) {
                $account->labelsAsKeywords = 'keywords' === $event->getForm()->get('labelsAsKeywords')->getData();
            }
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $account = $event->getData();

            if (false === $account instanceof Account) {
                return;
            }

            $chosen = $event->getForm()->get('pop3DeleteMode')->getData();

            // The field hands back the enum case, not its string: passed to
            // fromSetting() as it was, every save read as Keep and Delete
            // could never be chosen. Anything else is unrecognised, and reads
            // as Keep by Pop3DeleteMode's own rule.
            $account->pop3DeleteMode = $chosen instanceof Pop3DeleteMode
                ? $chosen
                : Pop3DeleteMode::fromSetting($chosen);
        });

        // What the account had before the form wrote on it: `always_empty`
        // submits a blank for an untouched field, and by POST_SUBMIT that
        // blank is already on the entity.
        $stored = null;

        $builder->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event) use (&$stored): void {
            $account = $event->getData();
            $stored  = $account instanceof Account ? $account->smtpPassword : null;
            $user    = $account instanceof Account ? $account->smtpUsername : null;

            // Ticked for an account that has either of the two.
            $event->getForm()->get('separateSmtpPassword')->setData(
                (null !== $stored && '' !== $stored) || (null !== $user && '' !== trim($user)),
            );
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use (&$stored): void {
            $account = $event->getData();

            if (false === $account instanceof Account) {
                return;
            }

            // Box clear: one sign-in for both, whatever the hidden fields
            // were sent with.
            if (true !== $event->getForm()->get('separateSmtpPassword')->getData()) {
                $account->smtpUsername = null;
                $account->smtpPassword = null;

                return;
            }

            // Box ticked, username blank: the account's own. Stored as null
            // rather than '' so "has none" has one spelling.
            if (null !== $account->smtpUsername && '' === trim($account->smtpUsername)) {
                $account->smtpUsername = null;
            }

            // Box ticked, field blank: keep the stored one — the same rule the
            // password above it follows on the edit form. On a new account
            // there is none, and the account simply has no second password.
            if (null === $account->smtpPassword || '' === $account->smtpPassword) {
                $account->smtpPassword = $stored;
            }
        });
    }

    /**
     * Does Gmail collect this account's mail? (#842) Asked here, when the
     * account is added, because nothing in the mail can say. Only of somebody
     * with a Gmail account it could be.
     *
     * Not mapped, for receiving and sending's reason: on an account that exists
     * the change goes through GmailCollection, which the edit action calls; a
     * new one has no mail to unlink and takes it straight onto its column.
     *
     * @param FormBuilderInterface<mixed> $builder
     */
    private function addGmailCollection(FormBuilderInterface $builder): void
    {
        $user    = $this->security->getUser();
        $account = $builder->getData();

        if (false === $user instanceof User) {
            return;
        }

        $carriers = $this->gmailCollection->carriersFor($account instanceof Account ? $account : new Account(), $user);

        if ([] === $carriers) {
            return;
        }

        $builder->add('gmailCollectedBy', ChoiceType::class, [
            'mapped'                    => false,
            'required'                  => false,
            'label'                     => 'account.form.gmail.question_other_blank',
            'placeholder'               => 'account.form.gmail.no_other',
            'choices'                   => $carriers,
            'choice_value'              => static fn (?Account $carrier): string => (string) $carrier?->id,
            'choice_label'              => fn (Account $carrier): string => $this->translator->trans('account.form.gmail.yes_other', ['%account%' => $this->serviceName->title($carrier)]),
            'choice_translation_domain' => false,
            'data'                      => $account instanceof Account ? $account->gmailCollectedBy : null,
            'attr'                      => ['class' => 'form-select'],
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $account = $event->getData();

            if ($account instanceof Account && null === $account->id) {
                $account->gmailCollectedBy = $event->getForm()->get('gmailCollectedBy')->getData();
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'       => Account::class,
            'require_password' => true,
            // The edit form: the address is shown, and not changed (#666).
            'address_locked'   => false,
            // Filled in by an administrator for somebody else (#988).
            'for_other_user'   => false,
        ]);

        $resolver->setAllowedTypes('require_password', 'bool');
        $resolver->setAllowedTypes('address_locked', 'bool');
        $resolver->setAllowedTypes('for_other_user', 'bool');
    }

    /**
     * Blank refused only while the half the field belongs to is switched on
     * (#628): the incoming server and port while receiving is, the SMTP
     * server while sending is. Switched off, the section is folded away and
     * whatever it still holds is kept but not asked for.
     *
     * Read off the switch on the form, not off the account: on the edit form
     * the account still carries the position from before the submit, and the
     * switch is what the person is asking for. JMAP sends through its own
     * server when it takes submissions, so an SMTP host is never required of
     * it — Account::lacksServerFor() makes the same exception.
     */
    private static function requiredWhile(string $switch, string $message): Callback
    {
        return new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($switch, $message): void {
            $form = $context->getRoot();

            if (true !== $form->get($switch)->getData()) {
                return;
            }

            $account = $form->getData();

            if ('sending' === $switch && $account instanceof Account && true === $account->isJmap()) {
                return;
            }

            if (null === $value || '' === trim((string) $value)) {
                $context->buildViolation($message)->addViolation();
            }
        });
    }

    /**
     * A hostname or an IP address, nothing that parses as more of a URL.
     *
     * The host is spliced into the mailer DSN and the IMAP socket address, so
     * `mail.example.com?verify_peer=0` was not a typo but a second option
     * string. See MailServerHost. Blank is NotBlank's business, or allowed.
     */
    private static function hostConstraint(): Callback
    {
        return new Callback(static function (?string $host, ExecutionContextInterface $context): void {
            if (null === $host || '' === $host || true === MailServerHost::isValid($host)) {
                return;
            }

            $context->buildViolation('account.host_invalid')->addViolation();
        });
    }
}
