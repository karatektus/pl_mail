<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Contact;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use Doctrine\Common\Collections\Collection;
use App\Repository\Mail\Contact\ContactRepository;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Moves recipients between the two shapes the composer keeps them in.
 *
 * A Message stores addresses as {name, address} JSON, because that is what a
 * mail header is. The To/Cc/Bcc fields are Contact autocompletes, because that
 * is what an address book is. Neither shape can be dropped: the JSON survives a
 * contact being deleted, and the autocomplete cannot render an address that is
 * not a Contact row.
 *
 * So the two directions are here together, as one pair — they have to stay
 * inverse, and the interesting half is not the copying but the reconciliation
 * with the address book that hydrate() has to do on the way.
 */
final readonly class DraftAddressFields
{
    /** @var list<string> */
    private const array FIELDS = ['toAddresses', 'ccAddresses', 'bccAddresses', 'replyToAddresses'];

    /**
     * The hidden field that carries each recipient's name from the header
     * across the round trip, as a JSON object of address => name.
     */
    public const string NAMES_FIELD = 'recipientNames';

    public function __construct(
        private ContactRepository $contactRepository,
    ) {
    }

    /**
     * Fill the autocomplete fields from the addresses stored on the draft.
     *
     * Addresses typed freehand may have no contact row yet, so those are
     * harvested on the spot — the field cannot represent an address that is not
     * a Contact.
     */
    public function hydrate(FormInterface $form, Message $message, ?UserInterface $user): void
    {
        // The compose routes are behind the firewall, so this is a guard rather
        // than a case: without a user there is no address book to reconcile
        // against, and the fields stay as the form built them.
        if (false === $user instanceof User) {
            return;
        }

        $groups  = $this->storedAddresses($message);
        $pending = [];

        foreach ($groups as $addresses) {
            foreach ($addresses as $addr) {
                $email = mb_strtolower(trim($addr['address'] ?? ''));

                if ($email === '') {
                    continue;
                }

                // An address can stand in two rows, and a default Reply-To
                // has no name: it must not take the one To has for it.
                $name = self::cleanName($addr['name'] ?? '');

                $pending[$email] = ['email' => $email, 'name' => '' !== $name ? $name : ($pending[$email]['name'] ?? null)];
            }
        }

        if (count($pending) === 0) {
            return;
        }

        $this->carryNames($form, $pending);

        $contacts = $this->contactRepository->findByEmailsForUser($user, array_keys($pending));

        $missing = array_values(array_filter(
            $pending,
            static fn(array $addr): bool => false === array_key_exists($addr['email'], $contacts),
        ));

        // Only upsert what is genuinely absent — upsertBatch bumps frequency,
        // and merely opening a draft is not a new contact signal.
        if (count($missing) > 0) {
            $this->contactRepository->upsertBatch($user, $missing);
            $contacts = $this->contactRepository->findByEmailsForUser($user, array_keys($pending));
        }

        foreach ($groups as $field => $addresses) {
            $selected = [];

            foreach ($addresses as $addr) {
                $email = mb_strtolower(trim($addr['address'] ?? ''));

                if (true === array_key_exists($email, $contacts)) {
                    $selected[] = $contacts[$email];
                }
            }

            $form->get($field)->setData($selected);
        }
    }

    /**
     * Write the selected contacts back onto the draft.
     *
     * A submitted row with nothing in it clears the draft's field: emptying a
     * row is how an address is taken off. A multiple select with nothing chosen
     * posts nothing, so "empty" and "absent" cannot be told apart, and the
     * window always carries every row. An empty row used to mean "unchanged",
     * from when a mapped CollectionType was a second source for the same
     * property; with that gone, a Cc taken off came back when the draft was
     * opened again, and went out with the mail (#1237). A form that was not
     * submitted changes nothing.
     */
    public function apply(FormInterface $form, Message $message): void
    {
        $names = $this->submittedNames($form) + self::storedNames($message);

        foreach (self::FIELDS as $field) {
            $addresses = $this->selectedAddresses($form, $field, $names);

            if ([] !== $addresses) {
                $message->{$field} = $addresses;
            } elseif (true === $form->isSubmitted()) {
                $message->{$field} = null;
            }
        }
    }

    /**
     * The name each address goes by on this message, keyed by the lowercased
     * address. Only names that are there: an empty one falls through to the
     * contact's.
     *
     * The name a header gave is the one a reply has to keep. The contact row
     * holds one name per address, the last one the harvest saw, and a shared
     * address (a help desk, a team inbox, a no-reply sender with a person
     * behind it) is written to by many people under many names: the contact's
     * name is whoever happened to come last, not who this message is to.
     *
     * @return array<string, string>
     */
    public static function storedNames(Message $message): array
    {
        $names = [];

        foreach ([$message->toAddresses, $message->ccAddresses, $message->bccAddresses, $message->replyToAddresses] as $addresses) {
            foreach ($addresses ?? [] as $addr) {
                $email = mb_strtolower(trim((string) ($addr['address'] ?? '')));
                $name  = self::cleanName($addr['name'] ?? '');

                if ('' !== $email && '' !== $name && false === array_key_exists($email, $names)) {
                    $names[$email] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * The window does not keep the message it was opened with: a reply's
     * first autosave binds to a brand new one (see ReplyDraftBuilder), so the
     * names ride along in a hidden field, or that save would fall back to the
     * contacts' names.
     *
     * @param array<string, array{email: string, name: mixed}> $pending
     */
    private function carryNames(FormInterface $form, array $pending): void
    {
        if (false === $form->has(self::NAMES_FIELD)) {
            return;
        }

        $names = [];

        foreach ($pending as $email => $addr) {
            $name = self::cleanName($addr['name'] ?? '');

            if ('' !== $name) {
                $names[$email] = $name;
            }
        }

        $form->get(self::NAMES_FIELD)->setData([] === $names ? '' : json_encode($names, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>
     */
    private function submittedNames(FormInterface $form): array
    {
        if (false === $form->has(self::NAMES_FIELD)) {
            return [];
        }

        $raw = $form->get(self::NAMES_FIELD)->getData();

        if (false === is_string($raw) || '' === $raw) {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (false === is_array($decoded)) {
            return [];
        }

        $names = [];

        foreach ($decoded as $email => $name) {
            $name = self::cleanName($name);

            if (true === is_string($email) && '' !== $name) {
                $names[mb_strtolower(trim($email))] = $name;
            }
        }

        return $names;
    }

    /** One line of text, or nothing: it goes into a header. */
    private static function cleanName(mixed $name): string
    {
        if (false === is_string($name)) {
            return '';
        }

        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function storedAddresses(Message $message): array
    {
        $stored = [];

        foreach (self::FIELDS as $field) {
            $stored[$field] = $message->{$field} ?? [];
        }

        return $stored;
    }

    /**
     * @param array<string, string> $names lowercased address => the name it goes by here
     *
     * @return list<array{name: string, address: string}>
     */
    private function selectedAddresses(FormInterface $form, string $field, array $names): array
    {
        /** @var Collection<int, Contact>|null $contacts */
        $contacts = $form->get($field)->getData();

        if (null === $contacts) {
            return [];
        }

        $result = [];

        foreach ($contacts as $contact) {
            $email = $contact->email ?? '';

            $result[] = [
                'name'    => $names[mb_strtolower($email)] ?? $contact->displayName ?? '',
                'address' => $email,
            ];
        }

        return array_values(array_filter($result, static fn(array $a): bool => $a['address'] !== ''));
    }
}
