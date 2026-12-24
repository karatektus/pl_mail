<?php

declare(strict_types=1);

namespace App\Form;

use App\Domain\Enum\Mail\MessagePriority;
use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Contact;
use App\Entity\Mail\Message;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Mail\DraftAddressFields;
use App\Service\Mail\SenderResolver;
use App\Service\Mail\SendPermission;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\SendSize\SendSizeLimit;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class ComposeType extends AbstractType
{
    public function __construct(
        private readonly RouterInterface   $router,
        private readonly AccountRepository $accountRepository,
        private readonly TranslatorInterface $translator,
        private readonly SendPermission    $permission,
        private readonly SharedMailboxPreferences $sharedMailboxes,
        private readonly ?SendSizeLimit $sendSizes = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var UserInterface $user */
        $user = $options['user'];

        $draft   = ($options['data'] ?? null) instanceof Message ? $options['data'] : null;
        $choices = $this->fromChoices($user);

        // A draft already going out from a catch-all address — a reply to mail
        // that came in for one — needs that address among the options, or the
        // window could not show what it is about to send as.
        //
        // isset(), because a message that has not been filed under an account
        // yet — the one send() binds a first POST to — has no account to read:
        // the property is typed and uninitialised, not null.
        if (null !== $draft && true === isset($draft->account, $draft->fromAddress)) {
            $choices += $this->catchAllOption($user, $draft->account->id . '|' . strtolower($draft->fromAddress), $choices);
        }

        $builder
            // Unmapped. Value is a "accountId|address" token: the option the
            // user picks resolves BOTH the sending account (Drafts label +
            // IMAP drafts mailbox, via applyAccount()) and the exact From
            // address. One option per sendable alias; accounts with no aliases
            // yet contribute a single option for their display address.
            // Pre-set on render with SenderResolver::tokenFor().
            ->add('account', ChoiceType::class, $this->fromField($choices))

            // The `send` group is only applied by ComposeController::send(), so
            // a draft may be saved with no recipient at all — which is the
            // point of a draft — while an actual send may not.
            //
            // This is the server's half of the accidental-send guard, and it
            // has to be the server's: the window can be bypassed, and an
            // address that never resolved to a Contact arrives here as an
            // empty selection rather than as a bad string (see
            // ContactAutocompleteField, which drops what it cannot validate).
            // "No valid recipient" and "no recipient" are therefore the same
            // failure by the time the form is bound, and one rule covers both.
            //
            // Counted across To, Cc and Bcc, as the window's own guard does: a
            // mail sent only to Bcc is a normal thing to want (a list kept
            // private, a copy to oneself), and SMTP, Gmail and Graph all take
            // it. The rule sits on To so the refusal shows where the user looks
            // first.
            ->add('toAddresses', ContactAutocompleteField::class, [
                'mapped'       => false,
                'choice_label' => $this->recipientLabel($draft),
                'constraints'  => [
                    new Callback(
                        callback: self::requireARecipient(...),
                        groups: ['send'],
                    ),
                ],
            ])

            ->add('ccAddresses', ContactAutocompleteField::class, [
                'required'     => false,
                'mapped'       => false,
                'choice_label' => $this->recipientLabel($draft),
            ])

            ->add('bccAddresses', ContactAutocompleteField::class, [
                'required'     => false,
                'mapped'       => false,
                'choice_label' => $this->recipientLabel($draft),
            ])

            // Where replies go (#1237). The same field as the recipients, so
            // it suggests and checks addresses the same way; not counted by
            // validateRecipients(), since nobody is sent anything through it.
            ->add('replyToAddresses', ContactAutocompleteField::class, [
                'required'     => false,
                'mapped'       => false,
                'choice_label' => $this->recipientLabel($draft),
            ])

            // Each recipient's name as the message has it, across the round
            // trip: see DraftAddressFields::carryNames().
            ->add(DraftAddressFields::NAMES_FIELD, HiddenType::class, [
                'mapped'   => false,
                'required' => false,
            ])

            ->add('subject', TextType::class, [
                'label' => false,
                'required' => false,
                'attr' => ['placeholder' => 'Subject'],
            ])

            ->add('bodyHtml', TextareaType::class, [
                'label' => false,
                'required' => false,
                'attr' => [
                    'placeholder' => '',
                    'rows' => 10,
                    'data-compose--compose-target' => 'body',
                ],
            ])

            // The plain-text surface, and only that: in rich mode the window
            // disables this control so it is not submitted at all, which binds
            // it to null and lets DraftPersister derive the text part from the
            // HTML as it always has. In plain-text mode the HTML body is
            // submitted empty and THIS is the message — see DraftPersister::save().
            //
            // Mapped onto Message::$bodyText, a column that already exists, so
            // plain-text mode needs no migration and survives a reload: a draft
            // with text and no HTML reopens as a plain-text draft because that
            // is precisely what it is.
            ->add('bodyText', TextareaType::class, [
                'label'    => false,
                'required' => false,
            ])

            // ── The more-options menu's two settings ──────────────────────
            //
            // Mapped, so they land on the Message the form is bound to and
            // DraftPersister persists them with everything else; the send path
            // then turns them into headers in MessageSendService::buildEmail().
            //
            // The window renders with `render_rest: false`, so neither of these
            // appears until the menu explicitly renders it — which is the point.
            // The control that sets them is a dropdown, not a form row, so the
            // markup is a hidden input the menu writes into rather than a widget
            // Symfony draws.
            //
            // EnumType rather than a plain hidden field: it is what refuses a
            // priority the enum does not define, so a hand-posted value cannot
            // reach the header builder. Absent from the POST, it binds null,
            // which is the "no opinion" state and emits no headers.
            ->add('priority', EnumType::class, [
                'label'    => false,
                'required' => false,
                'class'    => MessagePriority::class,
            ])

            // CheckboxType because a request either was made or was not; absent
            // from the POST it binds false, which is the correct reading of a
            // menu item that is not ticked.
            ->add('readReceiptRequested', CheckboxType::class, [
                'label'    => false,
                'required' => false,
            ]);

        // The same admission on the way back in. A window that opened on a
        // catch-all address posts a token no list of aliases contains, and the
        // form that receives the POST is built afresh — for a first send there
        // is no stored draft yet to read the address off. So the token itself
        // is checked, against the same rule: an active account of this user,
        // and an address at one of its catch-all domains. Anything else stays
        // exactly as refused as it was.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($user, $choices): void {
            $data  = $event->getData();
            $token = true === is_array($data) ? ($data['account'] ?? null) : null;

            if (false === is_string($token)) {
                return;
            }

            $extra = $this->catchAllOption($user, $token, $choices);

            if ([] !== $extra) {
                $event->getForm()->add('account', ChoiceType::class, $this->fromField($choices + $extra));
            }
        });
    }

    /**
     * The From field over a set of options.
     *
     * The choices are the tokens themselves, and the text shown for each comes
     * from `choice_label`. They used to be `label => token`, which let an
     * option overwrite another (#704): two accounts that both send as one
     * address under one sender name — Gmail's "Send mail as", listed on both
     * sides — produce the same label, and the later account's token replaced
     * the earlier one's in place. The window then opened on a token that was no
     * longer an option, showed an empty From, and the browser posted the first
     * option instead: the other account, with nothing on screen to say so. A
     * token is unique by construction, so as the key it cannot collide.
     *
     * Required for a send (`send` group, as the recipients are), not for a
     * draft. The select posts an empty value when the window opened on a token
     * that is not among the options (see the template); a draft saved that way
     * stays on its account, but a send is refused rather than guessed at.
     *
     * @param array<string,array{account: Account, label: string, mode?: SendRight|null}> $options
     *
     * @return array<string,mixed>
     */
    private function fromField(array $options): array
    {
        $labels = $this->distinctLabels($options);

        // What each From can send (#1205), for the window to measure the
        // draft against before Send is pressed. Read from what is kept on the
        // account; an answer that is missing or old is fetched by a worker,
        // and the window shows nothing for that From until it is there.
        $limits = [];
        $graph  = [];

        foreach ($options as $token => $option) {
            $this->sendSizes?->refreshIfStale($option['account']);
            $limits[$token] = $this->sendSizes?->limitFor($option['account']);
            $graph[$token]  = true === $option['account']->isMicrosoft() && false === $option['account']->sendsOverOutlookSmtp;
        }

        return [
            'label'                     => false,
            'mapped'                    => false,
            'choices'                   => array_map(strval(...), array_keys($labels)),
            'choice_value'              => static fn (?string $token): string => $token ?? '',
            'choice_label'              => static fn (string $token): string => $labels[$token] ?? $token,
            'choice_translation_domain' => false,
            // A shared mailbox's options say how they send (#1004); the
            // window draws them in a group of their own with that word.
            'choice_attr'               => static fn (string $token): array => array_filter([
                'data-send-mode'  => ($options[$token]['mode'] ?? null)?->value,
                'data-send-limit' => $limits[$token] ?? null,
                'data-send-via-graph' => true === ($graph[$token] ?? false) ? '1' : null,
            ], static fn (mixed $value): bool => null !== $value),
            'attr'                      => ['class' => 'compose-from-select'],
            // ChoiceType keeps its errors to itself, and the window has no
            // place under a From line that is a custom menu; the message's
            // own error block is where a refusal is seen.
            'error_bubbling'            => true,
            'constraints'               => [
                new NotBlank(message: 'compose.from_required', groups: ['send']),
            ],
        ];
    }

    /**
     * The text for each option, told apart where two would read the same.
     *
     * Keying by token stops one option replacing another, but two options
     * still showing "Jane Doe <a@example.com>" would leave the user unable to
     * see which account each one sends through. Only the clashing ones get the
     * account added; everyone else's From reads as it always did.
     *
     * @param array<string,array{account: Account, label: string, mode?: SendRight|null}> $options
     *
     * @return array<string,string>  token => label
     */
    private function distinctLabels(array $options): array
    {
        $seen = array_count_values(array_column($options, 'label'));

        $labels = [];

        foreach ($options as $token => $option) {
            $labels[(string) $token] = $seen[$option['label']] > 1
                ? $this->translator->trans('compose.from_via', [
                    '%label%'   => $option['label'],
                    '%account%' => $option['account']->email ?? $option['account']->displayAddress ?? $option['account']->name ?? (string) $option['account']->id,
                ])
                : $option['label'];
        }

        return $labels;
    }

    /**
     * The one extra From option a catch-all address needs, or nothing.
     *
     * Nothing when the token is already an option, when it does not name an
     * active account of this user, or when its address is not at one of that
     * account's catch-all domains (Account::catchesAddress()). The token comes
     * from the browser on a submit, so this is the authorisation for sending
     * as an address no alias row names.
     *
     * @param array<string,array{account: Account, label: string, mode?: SendRight|null}> $options
     *
     * @return array<string,array{account: Account, label: string, mode?: SendRight|null}>  at most one entry
     */
    private function catchAllOption(UserInterface $user, string $token, array $options): array
    {
        if (true === isset($options[$token]) || false === str_contains($token, '|')) {
            return [];
        }

        [$id, $address] = explode('|', $token, 2);

        if (false === ctype_digit($id) || $address !== AddressHelper::email($address) || false === AddressHelper::isValidEmail($address)) {
            return [];
        }

        $account = $this->accountRepository->find((int) $id);

        if (
            null === $account
            || false === $user instanceof User
            || false === $account->sendEnabled
            || false === $account->catchesAddress($address)
            || ($account->usr !== $user && false === $this->permission->mayDraftWith($user, $account, $address))
        ) {
            return [];
        }

        $mode = $account->usr === $user ? null : $this->permission->modeFor($user, $account);

        return [$token => [
            'account' => $account,
            'label'   => $this->fromLabel($address, $this->permission->senderNameFor($user, $account, $address)),
            'mode'    => $mode,
        ]];
    }

    /**
     * One option per address each sending account may use, keyed by its
     * "accountId|address" token.
     *
     * @return array<string,array{account: Account, label: string, mode?: SendRight|null}>
     */
    private function fromChoices(UserInterface $user): array
    {
        $choices = [];

        foreach ($this->accountRepository->findForUserOrdered($user) as $account) {
            // Sending, not receiving (#628): a relay with no mailbox is a
            // sender, and a mailbox whose provider offers no SMTP is not.
            if (false === $account->sendEnabled) {
                continue;
            }

            $sendable = $account->sendableAliases;

            if (count($sendable) === 0) {
                $address = $account->displayAddress ?? $account->email;

                if (null !== $address && '' !== $address) {
                    $choices[$account->id . '|' . $address] = ['account' => $account, 'label' => $this->fromLabel($address, $account->name)];
                }

                continue;
            }

            foreach ($sendable as $alias) {
                $choices[$account->id . '|' . $alias->address] = [
                    'account' => $account,
                    'label'   => $this->fromLabel($alias->address, $account->senderNameFor($alias->address)),
                ];

                // Each other name is an option of its own, under its address
                // (#764), whose token carries the name — SenderResolver.
                foreach ($alias->otherNames as $name) {
                    $choices[SenderResolver::namedToken($account, $alias->address, $name)] = [
                        'account' => $account,
                        'label'   => $this->fromLabel($alias->address, $name),
                    ];
                }
            }
        }

        return $choices + $this->sharedChoices($user);
    }

    /**
     * The accounts at which an address may be typed into From (#93), for the
     * row at the foot of the From menu: one entry per account of the user's
     * own that sends and has catch-all domains.
     *
     * Only the person's own accounts. A shared mailbox lists the addresses a
     * member may use (SendPermission::addressesFor()), and an address typed
     * at its domain is not among them; ComposeType's submit check would refuse
     * it, so the menu does not offer it.
     *
     * The typed address goes back as an ordinary "accountId|address" token
     * and is admitted by catchAllOption(), the same check a reply from a
     * catch-all address already passes, so nothing here decides who may send
     * as what.
     *
     * @return list<array{token: string, label: string, name: string, domains: list<string>}>
     */
    private function catchAllFrom(UserInterface $user): array
    {
        $entries = [];

        foreach ($this->accountRepository->findForUserOrdered($user) as $account) {
            if ($account->usr !== $user || false === $account->sendEnabled || [] === $account->catchAllDomains) {
                continue;
            }

            $entries[] = [
                'token'   => (string) $account->id,
                'label'   => (string) ($account->nickname ?? $account->displayAddress ?? $account->email ?? ''),
                // The name such an address sends under: it has no alias row,
                // so the account's (Account::senderNameFor()).
                'name'    => (string) ($account->name ?? ''),
                'domains' => $account->catchAllDomains,
            ];
        }

        return $entries;
    }

    /**
     * The shared mailboxes this person may send from (#1004), after their
     * own addresses: only the addresses their access allows, each marked with
     * how it sends — as the mailbox, or on behalf of it. Hidden ones stay out,
     * as they do of the sidebar.
     *
     * @return array<string,array{account: Account, label: string, mode: SendRight}>
     */
    private function sharedChoices(UserInterface $user): array
    {
        if (false === $user instanceof User) {
            return [];
        }

        $choices = [];

        foreach ($this->sharedMailboxes->listed($user) as $entry) {
            if (true === $entry['hidden']) {
                continue;
            }

            $account = $entry['account'];
            $mode    = $this->permission->modeFor($user, $account);

            if (SendRight::None === $mode) {
                continue;
            }

            foreach ($this->permission->addressesFor($user, $account) as $address) {
                $choices[$account->id . '|' . $address] = [
                    'account' => $account,
                    'label'   => $this->fromLabel($address, $this->permission->senderNameFor($user, $account, $address)),
                    'mode'    => $mode,
                ];
            }
        }

        return $choices;
    }

    private function fromLabel(string $address, ?string $name): string
    {
        $name = null !== $name ? trim($name) : '';

        return '' !== $name ? sprintf('%s <%s>', $name, $address) : $address;
    }

    /**
     * Refuse a send with nobody in To, Cc or Bcc.
     *
     * Read off the bound form rather than off the Message: the three fields are
     * unmapped, and the controller copies them onto the entity only after
     * validation has run.
     */
    private static function requireARecipient(mixed $to, ExecutionContextInterface $context): void
    {
        $field = $context->getObject();

        if (false === $field instanceof FormInterface || null === $field->getParent()) {
            return;
        }

        $form = $field->getParent();

        foreach (['toAddresses', 'ccAddresses', 'bccAddresses'] as $name) {
            $selected = $form->get($name)->getData();

            if (true === is_countable($selected) && count($selected) > 0) {
                return;
            }
        }

        $context->buildViolation('compose.recipient_required')->addViolation();
    }

    /**
     * A chip names the recipient as the message does, not as the contact row
     * does: a reply to a help desk is to the name its Reply-To gave, whoever
     * else has written from that address since.
     *
     * Read when the view is built, not now: by then apply() has written the
     * names onto the message a POST bound to.
     */
    private function recipientLabel(?Message $draft): \Closure
    {
        return static fn(Contact $contact): string => ContactAutocompleteField::label(
            $contact,
            null === $draft ? null : (DraftAddressFields::storedNames($draft)[mb_strtolower((string) $contact->email)] ?? null),
        );
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['catch_all_from'] = null !== $options['user'] ? $this->catchAllFrom($options['user']) : [];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Message::class,
            'action' => $this->router->generate('app_compose_mail_send'),
            'method' => 'POST',
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'compose',
            'validation_groups' => ['Default'],
            'user' => null,
            'attr' => ['data-turbo-stream' => 'true'],
        ]);

        $resolver->setRequired('user');
    }
}
