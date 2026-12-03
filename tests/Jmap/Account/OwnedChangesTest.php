<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Jmap\Account\OwnedChanges;
use App\Jmap\Account\Owner;
use PHPUnit\Framework\TestCase;

/**
 * One account's share of a user-wide delta: nothing of another account's,
 * and anything that left this account reported destroyed.
 */
final class OwnedChangesTest extends TestCase
{
    public function testEachIdIsReportedByWhoOwnsItNow(): void
    {
        $split = OwnedChanges::for(
            Owner::local(),
            created: ['1', '2', '3'],
            updated: ['4', '5', '6'],
            destroyed: ['7'],
            ownerOf: ['1' => 'local', '2' => 'c9', '4' => 'local', '5' => '12'],
        );

        self::assertSame(['1'], $split['created'], 'created elsewhere, or created and gone, is nothing to this account');
        self::assertSame(['4'], $split['updated']);
        self::assertSame(['7', '5', '6'], $split['destroyed'], 'moved away and gone are both gone from here');
    }

    public function testOnlyNumericIdsAreLookedUp(): void
    {
        self::assertSame([1, 2], OwnedChanges::idsToPlace(['1', 'x'], ['2', '1']));
    }
}
