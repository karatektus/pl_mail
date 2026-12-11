<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Session;

use App\Domain\Enum\Mail\MailRight;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;

/**
 * Whether a person's own mailbox is shared (#1105), on its
 * `urn:plmail:params:jmap:account` entry.
 *
 * An app offers Share… where the policy allows new shares, and also where the
 * mailbox already has some, so they can be taken away while the policy is
 * off. The policy is in the Session; this is the other half.
 */
final class SharedOwnCapabilityTest extends JmapTestCase
{
    public function testAMailboxWithNoSharesIsNotShared(): void
    {
        self::assertFalse($this->appearance()['shared']);
    }

    /** Personal shares are live with team features off (#1094), and so is the flag. */
    public function testAMailboxSharedWithSomebodyIsShared(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);

        $partner            = new User();
        $partner->email     = 'partner-' . uniqid('', true) . '@example.test';
        $partner->nameFirst = 'Partner';
        $partner->nameLast  = 'Share';
        $partner->roles     = ['ROLE_USER'];
        $partner->password  = 'x';
        $this->em->persist($partner);

        $row            = AccountAccess::forUser($this->account, $partner);
        $row->mailRight = MailRight::Read;
        $this->em->persist($row);
        $this->em->flush();

        self::assertTrue($this->appearance()['shared']);
    }

    /**
     * @return array<string, mixed>
     */
    private function appearance(): array
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        return $session['accounts'][$this->accountId()]['accountCapabilities'][Capability::ACCOUNT];
    }
}
