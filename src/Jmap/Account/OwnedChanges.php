<?php

declare(strict_types=1);

namespace App\Jmap\Account;

/**
 * One account's share of a user-wide change delta.
 *
 * The change logs are kept per user, and so are the state strings: every owner
 * account of a user reports the same state for a type. That costs a client a
 * spurious state change now and then, which RFC 8620 §5.2 allows, and spares a
 * log per account. What a `/changes` call must not do is hand one account the
 * ids of another's objects, so the delta is split here by who owns each object
 * NOW:
 *
 *  - created and still in this account: created; elsewhere or gone: left out,
 *    as this account never had it.
 *  - updated and still in this account: updated. Updated and now in another
 *    account, or gone: destroyed here — it left this account, which is the one
 *    way a client learns to drop it from this account's cache.
 *  - destroyed: destroyed in every account. A client ignores an id it never
 *    had, and nothing is left to say whose it was.
 *
 * An object that moved INTO this account comes out as updated rather than
 * created; a client fetches both alike.
 */
final class OwnedChanges
{
    /**
     * @param list<string>             $created
     * @param list<string>             $updated
     * @param list<string>             $destroyed
     * @param array<array-key, string> $ownerOf   object id => owner account id, for the objects that
     *                                            still exist; a numeric id is an int key, as PHP makes it
     *
     * @return array{created: list<string>, updated: list<string>, destroyed: list<string>}
     */
    public static function for(Owner $owner, array $created, array $updated, array $destroyed, array $ownerOf): array
    {
        $mine = $owner->id();
        $keptCreated = [];
        $keptUpdated = [];

        foreach ($created as $id) {
            if ($mine === ($ownerOf[$id] ?? null)) {
                $keptCreated[] = $id;
            }
        }

        foreach ($updated as $id) {
            if ($mine === ($ownerOf[$id] ?? null)) {
                $keptUpdated[] = $id;

                continue;
            }

            $destroyed[] = $id;
        }

        return [
            'created' => $keptCreated,
            'updated' => $keptUpdated,
            'destroyed' => array_values(array_unique($destroyed)),
        ];
    }

    /**
     * The ids a lookup has to place: everything that may still exist.
     *
     * @param list<string> $created
     * @param list<string> $updated
     *
     * @return list<int>
     */
    public static function idsToPlace(array $created, array $updated): array
    {
        $ids = [];

        foreach ([...$created, ...$updated] as $id) {
            if (true === ctype_digit($id)) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
