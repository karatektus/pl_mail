<?php

declare(strict_types=1);

namespace App\Form;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Contact;
use App\Entity\User\User;
use App\Repository\Mail\Contact\ContactRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Event\PreSubmitEvent;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
class ContactAutocompleteField extends AbstractType
{
    public function __construct(
        private readonly ContactRepository $contactRepository,
        private readonly Security          $security,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // allow_options_create only enables the "Add …" row client-side. The
        // bundle submits entity IDs, so a created option arrives as the raw
        // typed address and the choice loader rejects it. Materialise a
        // Contact first and hand the loader the id it expects.
        //
        // The priority is load-bearing: ChoiceType registers its own PRE_SUBMIT
        // at 0, which runs every submitted value through the choice list and
        // drops the ones it does not know — a typed address among them. At the
        // default priority this listener only ever saw what survived that
        // filter (an empty array), and the form failed with "The selected
        // choice is invalid". Running first, it hands the filter ids instead.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, $this->resolveCreatedOptions(...), 512);
    }

    private function resolveCreatedOptions(PreSubmitEvent $event): void
    {
        $submitted = $event->getData();

        if (false === is_array($submitted)) {
            return;
        }

        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return;
        }

        $typed = [];

        foreach ($submitted as $value) {
            if (true === is_numeric($value)) {
                continue;
            }

            $email = AddressHelper::email((string) $value);

            // Normalised first: a pasted `"Name" <a@b>` is a perfectly good
            // address once the wrapper is off, and used to be dropped here.
            if (false === AddressHelper::isValidEmail($email)) {
                continue;
            }

            $typed[$email] = $email;
        }

        if (count($typed) === 0) {
            return;
        }

        $contacts = $this->contactRepository->findByEmailsForUser($user, array_keys($typed));
        $missing  = array_values(array_diff(array_keys($typed), array_keys($contacts)));

        if (count($missing) > 0) {
            $this->contactRepository->createUnsent($user, $missing);
            $contacts = $this->contactRepository->findByEmailsForUser($user, array_keys($typed));
        }

        $resolved = [];

        foreach ($submitted as $value) {
            if (true === is_numeric($value)) {
                $resolved[] = $value;

                continue;
            }

            $email = AddressHelper::email((string) $value);

            // Anything that still doesn't resolve was not a valid address —
            // dropping it here beats failing the whole form on one typo.
            if (true === array_key_exists($email, $contacts)) {
                $resolved[] = (string) $contacts[$email]->id;
            }
        }

        $event->setData($resolved);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                => Contact::class,

            // Scope every contact this field can see or accept to the signed-in
            // user. Without it `class` alone means "any Contact row in the
            // database", and Contact is per-user (uniq_contact_user_email, and
            // a usr_id FK) — so this was a cross-tenant hole with two mouths:
            //
            //  • the suggestion endpoint. WrappedEntityTypeAutocompleter takes
            //    this very option as the base query and falls back to an
            //    unfiltered createQueryBuilder(), so typing three letters
            //    listed other people's correspondents by name AND address.
            //  • the submitted value. The field posts contact IDS, and
            //    resolveCreatedOptions() below waves numerics straight through
            //    to the choice list — which, unscoped, happily resolved another
            //    user's id and addressed the message to their contact.
            //
            // One builder closes both, because the bundle reads it for the
            // endpoint and EntityType folds it into the choice loader that
            // validates the submission. LabelType does the same thing; this
            // field was the outlier.
            'query_builder'        => function (ContactRepository $repository): QueryBuilder {
                $user = $this->security->getUser();

                // The form is built in contexts with no session too, and
                // "no user" must mean "no contacts" rather than "all of them".
                return $repository->pickableBy($user instanceof User ? $user : null);
            },

            // Suggestions from ContactSuggester — the harvest and the address
            // book together — rather than the bundle's endpoint for this
            // entity, which searched the harvest alone and so never offered a
            // contact nobody had mailed yet. The query_builder above still
            // scopes what a submission may name. See
            // ContactController::recipients().
            'autocomplete_url'     => $this->urls->generate('app_contacts_autocomplete_recipients'),
            // From the first letter, as the search box suggests. The bundle's
            // default waits for three and says "No results found" before
            // then, which reads as an empty address book.
            'min_characters'       => 1,
            // No lookup on focus: an empty panel is refused here anyway
            // (compose_controller, _tameAddressField). And Tom Select 2.7.0
            // repeats a first lookup that typing has overtaken, which cancels
            // the lookup for what was typed: no suggestions at all.
            'preload'              => false,

            'placeholder'          => '',
            'multiple'             => true,
            'autocomplete'         => true,
            'allow_options_create' => true,
            'searchable_fields'    => ['email', 'displayName'],
            'choice_label'         => static fn(Contact $c): string => self::label($c),

            'tom_select_options' => [
                'plugins'          => ['remove_button'],
                'persist'          => false,
                'closeAfterSelect' => false,
                'openOnFocus'      => false,
                'hideSelected'     => true,

                // Tab commits the highlighted suggestion (or the typed
                // address) instead of leaving the field with it half-entered.
                // With the dropdown closed Tom Select leaves the keystroke
                // alone, and compose_controller moves focus on from there.
                'selectOnTab'      => true,

                // allow_options_create above only reaches Tom Select in newer
                // releases of the bundle: this one renders it as a valueless
                // data attribute, which Stimulus reads back as false, so the
                // "Add …" row never appeared and an address that is not
                // already a Contact could not be entered at all. Passing it
                // through here is the same switch, one layer down.
                'create'           => true,
                'createFilter'     => '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$',

                // Rows and chips are drawn by compose_controller
                // (_renderAddressFields): a renderer passed from here arrives as
                // a string, and Tom Select never runs it.
            ],
        ]);
    }

    /**
     * What a chip reads: `Name <address>`, or the bare address. $name, when
     * given, is the name this address goes by on the message being edited,
     * which wins over the contact's (see DraftAddressFields::storedNames()).
     */
    public static function label(Contact $contact, ?string $name = null): string
    {
        $name = null !== $name && '' !== $name ? $name : $contact->displayName;

        return null !== $name && '' !== $name
            ? sprintf('%s <%s>', $name, $contact->email)
            : (string) $contact->email;
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
