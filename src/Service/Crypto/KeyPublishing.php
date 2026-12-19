<?php

declare(strict_types=1);

namespace App\Service\Crypto;

use App\Domain\DTO\Crypto\KeyServerUpload;
use App\Domain\Enum\Crypto\AddressKeyStatus;
use App\Domain\Enum\Crypto\KeyPublicationState;
use App\Domain\Exception\ContactKeyRefused;
use App\Domain\Interface\KeyPublisherInterface;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\KeyPublication;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Crypto\AddressKey\AddressKeyRepository;
use App\Repository\Crypto\KeyPublication\KeyPublicationRepository;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Publishes the person's own key to a public key server, so that contacts
 * outside the installation's own domains — which plMail's Web Key Directory
 * covers (WkdDirectory) — can find it by address (phase 6g of #28).
 *
 * The other direction of KeyServerLookup, and held to the same rules:
 *
 *   - **Which servers.** Only those APP_KEY_SERVERS lists that have an upload
 *     API plMail speaks (KeyPublisherInterface — today keys.openpgp.org), and
 *     only for a person whose "Also look on public key servers" is on: that
 *     switch is the person saying plMail may talk to key servers at all.
 *   - **How.** From the server, through KeyFetcher: HTTPS, no redirects,
 *     private addresses refused, the timeout and the size limit, and the
 *     same per-person budget as the lookups. Only public keys travel — the
 *     server never needs a private one, not even for a revocation.
 *   - **When.** Only when the person asks, after a confirmation in the page
 *     that says the address will be tied to the key in public. Refreshing
 *     asks again only for what was already published.
 *
 * Publishing is two requests: the upload, which tells the server the key and
 * answers each address's state, and the confirmation request for the
 * addresses not yet confirmed, which makes the server mail each a link.
 * Until the link is clicked, a lookup by the address finds nothing — the
 * server's own guard against somebody uploading a key in another's name.
 *
 * When a published key is marked compromised, the browser hands over the key
 * with its revocation (it has the key open at that moment), and revoke()
 * uploads it to every server the key went to, so they hand out the revoked
 * key. That goes out even if the person has since switched key servers off
 * — they told that server about this key, and leaving it to vouch for a
 * compromised one is the worse outcome — but never to a server the
 * installation no longer lists. A server that cannot be reached then is
 * asked again on the next refresh, from the copy kept on the address key.
 *
 * A shared mailbox's key (#1035) is published the same way, by an
 * administrator from the mailbox's access page: to every server the
 * installation lists, whatever the administrator's own switch says — they
 * act for the installation there, not for themselves — and on their budget.
 * Each server mails its confirmation links to the mailbox's addresses, so
 * they land in the shared mailbox for any member to click. A replaced key is
 * published wherever the one before it was (republishMailbox()).
 */
final readonly class KeyPublishing
{
    /** @var array<string, KeyPublisherInterface> every server with an upload API, by host */
    private array $publishers;

    /**
     * @param iterable<KeyPublisherInterface> $known
     */
    public function __construct(
        private KeyFetcher               $fetcher,
        private PublicKeyReader          $reader,
        private KeyServerLookup          $keyServers,
        private AddressKeyRepository     $addressKeys,
        private KeyPublicationRepository $publications,
        private EntityManagerInterface   $entityManager,
        private ClockInterface           $clock,
        private LoggerInterface          $logger,
        private SendingKey               $sendingKeys,
        #[AutowireIterator('app.key_publisher')]
        iterable                         $known,
    ) {
        $byHost = [];

        foreach ($known as $publisher) {
            $byHost[$publisher->host()] = $publisher;
        }

        $this->publishers = $byHost;
    }

    /**
     * The servers this person can publish to, in the installation's order.
     *
     * @return list<string>
     */
    public function hostsFor(User $user): array
    {
        if (false === $this->keyServers->isEnabledFor($user)) {
            return [];
        }

        return $this->installed();
    }

    /**
     * Uploads the key and asks the server to mail every address of it not yet
     * confirmed a link. The person confirmed in the page before this was
     * called; the server is told nothing else.
     *
     * @return list<KeyPublication> the key's rows on that server, as it answered
     *
     * @throws ContactKeyRefused when it cannot be published — not offered,
     *         not a key in use, the server refused or could not be reached,
     *         or the person used up their budget
     */
    public function publish(User $user, int $addressKeyId, string $host, string $locale): array
    {
        $publisher = $this->publisherFor($user, $host);
        $key       = $this->owned($user, $addressKeyId);

        if (AddressKeyStatus::Active !== $key->status || [] === $key->addresses()) {
            throw new ContactKeyRefused('encryption.publish.not_active');
        }

        return $this->publishKey($user, $publisher, $key, $locale);
    }

    /**
     * Asks the server again what it holds, by uploading the same key —
     * which changes nothing there and mails nobody. Only for a key already
     * published there: refreshing must never be a way to publish. For a
     * compromised key it is the revocation that is uploaded, so one that did
     * not get through when the key was marked gets through now.
     *
     * @return list<KeyPublication>
     */
    public function refresh(User $user, int $addressKeyId, string $host): array
    {
        $key = $this->owned($user, $addressKeyId);

        if (null !== $key->revokedPublicKey) {
            $this->revokeOn($user, $key, strtolower($host));

            return $this->publications->findForKey($key);
        }

        $publisher = $this->publisherFor($user, $host);

        if ([] === $this->rowsOn($key, $publisher->host())) {
            throw new ContactKeyRefused('encryption.publish.not_published');
        }

        $this->fetcher->spend($user);

        return $this->keep($key, $publisher->host(), $this->upload($publisher, $key, $key->publicKey));
    }

    /**
     * The key, now marked compromised, with its revocation — as the browser
     * made it. Kept on the key, and uploaded to every server the key was
     * published to (see the class docblock for why the person's switch does
     * not stop this). A failure is logged and left for refresh(); marking
     * the key compromised does not wait on a key server.
     *
     * @throws ContactKeyRefused when $revoked is not this key, revoked
     */
    public function revoke(User $user, int $addressKeyId, string $revoked): void
    {
        $key        = $this->owned($user, $addressKeyId);
        $revokedKey = null;

        foreach ($this->reader->read($revoked) as $candidate) {
            if ($candidate->fingerprint === $key->fingerprint && true === $candidate->revoked) {
                $revokedKey = $candidate;
            }
        }

        if (null === $revokedKey) {
            throw new ContactKeyRefused('encryption.publish.not_a_revocation');
        }

        $key->keepRevocation($revokedKey->armored);
        $this->entityManager->flush();

        foreach (array_unique(array_map(static fn (KeyPublication $row): string => $row->host, $this->publications->findForKey($key))) as $host) {
            $this->revokeOn($user, $key, $host);
        }
    }

    /**
     * What the access page shows of a mailbox's publishing: its active key,
     * the servers it can go to, and each address's state on each.
     *
     * @return array{key: ?MailboxKey, hosts: list<string>, rows: list<KeyPublication>}
     */
    public function mailboxView(Account $account): array
    {
        $key = $this->activeMailboxKey($account);

        return [
            'key'   => $key,
            'hosts' => $this->installed(),
            'rows'  => null === $key ? [] : $this->publications->findForKey($key),
        ];
    }

    /**
     * publish() for a shared mailbox's active key, by an administrator.
     *
     * @return list<KeyPublication>
     *
     * @throws ContactKeyRefused
     */
    public function publishMailbox(User $admin, Account $account, string $host, string $locale): array
    {
        $publisher = $this->installedPublisher($host);
        $key       = $this->activeMailboxKey($account);

        if (null === $key || [] === $this->addressesOfKey($key)) {
            throw new ContactKeyRefused('encryption.publish.not_active');
        }

        return $this->publishKey($admin, $publisher, $key, $locale);
    }

    /**
     * refresh() for a shared mailbox's active key: only where it is published.
     *
     * @return list<KeyPublication>
     *
     * @throws ContactKeyRefused
     */
    public function refreshMailbox(User $admin, Account $account, string $host): array
    {
        $publisher = $this->installedPublisher($host);
        $key       = $this->activeMailboxKey($account);

        if (null === $key || [] === $this->rowsOn($key, $publisher->host())) {
            throw new ContactKeyRefused('encryption.publish.not_published');
        }

        $this->fetcher->spend($admin);

        return $this->keep($key, $publisher->host(), $this->upload($publisher, $key, $key->publicKey));
    }

    /**
     * After a mailbox's key was replaced: the new key to every server the old
     * one was published to, asking each to confirm its addresses again. A
     * server that cannot be reached is logged and left to the administrator,
     * who sees the new key unpublished there; replacing does not wait on it.
     */
    public function republishMailbox(User $admin, Account $account, MailboxKey $previous, string $locale): void
    {
        $key = $this->activeMailboxKey($account);

        if (null === $key || $key === $previous) {
            return;
        }

        foreach (array_unique(array_map(static fn (KeyPublication $row): string => $row->host, $this->publications->findForKey($previous))) as $host) {
            if (false === isset($this->publishers[$host]) || false === in_array($host, $this->installed(), true)) {
                continue;
            }

            try {
                $this->publishKey($admin, $this->publishers[$host], $key, $locale);
            } catch (ContactKeyRefused $refused) {
                $this->logger->warning('The replaced key of mailbox {account} was not published to {host} ({reason}).', [
                    'account' => $account->id,
                    'host'    => $host,
                    'reason'  => $refused->translationKey,
                ]);
            }
        }
    }

    /**
     * Every row of the person's, by address key id, for the keyring view.
     *
     * @return array<int, list<array{host: string, email: string, state: string, checkedAt: string}>>
     */
    public function view(User $user): array
    {
        $view = [];

        foreach ($this->publications->findForUserByKey($user) as $keyId => $rows) {
            $view[$keyId] = array_map(static fn (KeyPublication $row): array => [
                'host'      => $row->host,
                'email'     => $row->email,
                'state'     => $row->state->value,
                'checkedAt' => $row->checkedAt->format(DateTimeInterface::ATOM),
            ], $rows);
        }

        return $view;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * The servers the installation lists that plMail can publish to.
     *
     * @return list<string>
     */
    private function installed(): array
    {
        return array_values(array_filter($this->keyServers->hosts(), fn (string $host): bool => isset($this->publishers[$host])));
    }

    /**
     * The upload and the confirmation request, for a person's key or a
     * mailbox's, on $user's budget.
     *
     * @return list<KeyPublication>
     */
    private function publishKey(User $user, KeyPublisherInterface $publisher, AddressKey|MailboxKey $key, string $locale): array
    {
        $this->fetcher->spend($user);
        $upload = $this->upload($publisher, $key, $key->publicKey);
        $ask    = array_values(array_filter(
            $this->addressesOfKey($key),
            static fn (string $email): bool => true === ($upload->states[$email] ?? KeyPublicationState::Unpublished)->canAskToConfirm(),
        ));

        if ([] !== $ask && null !== $upload->token) {
            $answer = $this->fetcher->post($publisher->confirmUrl(), $publisher->confirmBody($upload->token, $ask, $locale));
            $upload = $publisher->read($answer->status, $answer->body) ?? $upload;
        }

        return $this->keep($key, $publisher->host(), $upload);
    }

    /** A server the installation lists, for an administrator acting for it. */
    private function installedPublisher(string $host): KeyPublisherInterface
    {
        $host = strtolower($host);

        if (false === in_array($host, $this->installed(), true)) {
            throw new ContactKeyRefused('admin.mailboxes.key.publish.unavailable');
        }

        return $this->publishers[$host];
    }

    private function activeMailboxKey(Account $account): ?MailboxKey
    {
        return $this->sendingKeys->mailbox($account);
    }

    /**
     * The addresses a key is published for: a person's key's bindings; a
     * mailbox key's user IDs that are still the mailbox's addresses.
     *
     * @return list<string>
     */
    private function addressesOfKey(AddressKey|MailboxKey $key): array
    {
        if ($key instanceof AddressKey) {
            return $key->addresses();
        }

        $owned = array_map('strtolower', $key->account->ownedAddresses);
        $ids   = $this->reader->read($key->publicKey)[0]->addresses ?? [];

        return array_values(array_intersect(array_map('strtolower', $ids), $owned));
    }

    private function publisherFor(User $user, string $host): KeyPublisherInterface
    {
        $host = strtolower($host);

        if (false === in_array($host, $this->hostsFor($user), true)) {
            throw new ContactKeyRefused('encryption.publish.unavailable');
        }

        return $this->publishers[$host];
    }

    private function owned(User $user, int $addressKeyId): AddressKey
    {
        $key = $this->addressKeys->find($addressKeyId);

        if (null === $key || $key->usr->id !== $user->id) {
            throw new ContactKeyRefused('encryption.publish.not_found');
        }

        return $key;
    }

    private function upload(KeyPublisherInterface $publisher, AddressKey|MailboxKey $key, string $armored): KeyServerUpload
    {
        $answer = $this->fetcher->post($publisher->uploadUrl(), $publisher->uploadBody($armored));
        $upload = $publisher->read($answer->status, $answer->body);

        if (null === $upload || $upload->fingerprint !== $key->fingerprint) {
            $this->logger->info('Publishing key {fingerprint} to {host} failed: HTTP {status}', [
                'fingerprint' => $key->fingerprint,
                'host'        => $publisher->host(),
                'status'      => $answer->status,
            ]);

            throw new ContactKeyRefused('encryption.publish.failed');
        }

        return $upload;
    }

    /**
     * The revocation to one server, if the installation still lists it.
     * Failing quietly: the copy on the key is uploaded again on refresh.
     */
    private function revokeOn(User $user, AddressKey $key, string $host): void
    {
        if (null === $key->revokedPublicKey || false === in_array($host, $this->installed(), true) || [] === $this->rowsOn($key, $host)) {
            return;
        }

        try {
            $this->fetcher->spend($user);
            $this->keep($key, $host, $this->upload($this->publishers[$host], $key, $key->revokedPublicKey));
        } catch (ContactKeyRefused $refused) {
            $this->logger->warning('The revocation of key {fingerprint} did not reach {host} ({reason}); it is sent again on the next refresh.', [
                'fingerprint' => $key->fingerprint,
                'host'        => $host,
                'reason'      => $refused->translationKey,
            ]);
        }
    }

    /**
     * @return list<KeyPublication>
     */
    private function rowsOn(AddressKey|MailboxKey $key, string $host): array
    {
        return array_values(array_filter($this->publications->findForKey($key), static fn (KeyPublication $row): bool => $host === $row->host));
    }

    /**
     * The server's answer, one row per address of the key. An address the
     * answer does not mention is one the server holds no user ID for — it
     * stripped it, or never saw it — which is "unpublished" in its words.
     *
     * @return list<KeyPublication>
     */
    private function keep(AddressKey|MailboxKey $key, string $host, KeyServerUpload $upload): array
    {
        $now  = $this->clock->now();
        $rows = [];

        foreach ($this->rowsOn($key, $host) as $row) {
            $rows[$row->email] = $row;
        }

        $revoked = $key instanceof AddressKey && null !== $key->revokedPublicKey;

        foreach ($this->addressesOfKey($key) as $email) {
            $state = $upload->states[$email] ?? (true === $revoked ? KeyPublicationState::Revoked : KeyPublicationState::Unpublished);

            if (isset($rows[$email])) {
                $rows[$email]->update($state, $now);
            } else {
                $rows[$email] = new KeyPublication($key, $host, $email, $state, $now);
                $this->entityManager->persist($rows[$email]);
            }
        }

        $this->entityManager->flush();

        return array_values($rows);
    }
}
