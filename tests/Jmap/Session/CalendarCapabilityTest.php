<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Session;

use App\Jmap\Method\MethodRegistry;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;
use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Integration\Provider;
use App\Entity\Calendar\Calendar;
use App\Entity\Integration\Integration;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\Owner;

/**
 * Calendars are advertised under the IETF draft's URN only, and under exactly
 * one account.
 *
 * Only the draft's URN since #879: plMail's own `urn:plmail:params:jmap:calendars`
 * answered in a second shape nothing but plMail's apps could read, and the
 * apps moved to this one. The test names the vendor spelling so that it does
 * not come back by accident.
 *
 * The second claim is arithmetic rather than taste. A plMail Calendar belongs to
 * the user, a JMAP account is one mail account, and a client keys every object
 * by (accountId, id) — so advertising calendars on all three of a user's
 * accounts would draw each calendar three times with no way to tell they are
 * one.
 */
final class CalendarCapabilityTest extends JmapTestCase
{
    private SessionBuilder $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = self::getContainer()->get(SessionBuilder::class);
    }

    public function testTheSessionAdvertisesTheCalendarsUnderTheDraftsUrnOnly(): void
    {
        $session = $this->sessions->build($this->user);

        self::assertSame('urn:ietf:params:jmap:calendars', Capability::CALENDARS);
        self::assertArrayHasKey(Capability::CALENDARS, $session['capabilities']);
        self::assertArrayNotHasKey('urn:plmail:params:jmap:calendars', $session['capabilities']);
        self::assertArrayNotHasKey('urn:plmail:params:jmap:calendars', $session['primaryAccounts']);
        self::assertArrayNotHasKey('urn:plmail:params:jmap:calendars', $session['accounts'][$this->accountId()]['accountCapabilities']);
        self::assertNotContains('urn:plmail:params:jmap:calendars', Capability::SUPPORTED);
    }

    /** A capability a client may not declare in "using" is a capability it cannot call. */
    public function testAClientMayDeclareItInUsing(): void
    {
        self::assertContains(Capability::CALENDARS, Capability::SUPPORTED);
    }

    /**
     * And a capability nothing can serve is worse than no capability, because a
     * client discovers it by calling.
     *
     * Methods reach the registry by DI tag, so a class that exists, compiles and
     * is fully tested is still unreachable if autoconfiguration stops applying to
     * its directory — a failure that shows up as unknownMethod at runtime and
     * nowhere in a suite that calls the classes directly.
     */
    public function testEveryAdvertisedMethodIsRegistered(): void
    {
        $registry = self::getContainer()->get(MethodRegistry::class);

        foreach (['Calendar/get', 'CalendarEvent/get', 'CalendarEvent/query', 'CalendarEvent/set'] as $name) {
            self::assertNotNull($registry->get($name), sprintf('"%s" is advertised but not registered', $name));
        }
    }

    /**
     * The local account holds the user's own calendars and is the primary one
     * for calendars, so a client that creates an event without picking a
     * calendar's account lands it there (pl_mail#923).
     */
    public function testTheLocalAccountIsThePrimaryCalendarAccount(): void
    {
        $session = $this->sessions->build($this->user);

        self::assertSame(Owner::LOCAL, $session['primaryAccounts'][Capability::CALENDARS]);
        self::assertSame(JmapAccounts::LOCAL_NAME, $session['accounts'][Owner::LOCAL]['name']);
        self::assertArrayHasKey(Capability::CALENDARS, $session['accounts'][Owner::LOCAL]['accountCapabilities']);
        self::assertArrayNotHasKey(Capability::MAIL, $session['accounts'][Owner::LOCAL]['accountCapabilities']);
    }

    /**
     * A mail account offers calendars only when it owns one. Without this the
     * same calendar was published once per connected account and a client
     * drew it as many times as the user has mailboxes.
     */
    public function testAMailAccountOffersCalendarsOnlyWhenItOwnsOne(): void
    {
        $second = $this->secondAccount();

        $session = $this->sessions->build($this->user);

        self::assertArrayNotHasKey(Capability::CALENDARS, $session['accounts'][(string) $second->id]['accountCapabilities']);
        self::assertArrayHasKey(Capability::MAIL, $session['accounts'][(string) $second->id]['accountCapabilities']);

        $calendar          = new Calendar();
        $calendar->usr     = $this->user;
        $calendar->account = $second;
        $calendar->name    = 'Extracted';
        $calendar->role    = CalendarRole::Account;
        $this->em->persist($calendar);
        $this->em->flush();

        $again = $this->sessions->build($this->user);

        self::assertArrayHasKey(Capability::CALENDARS, $again['accounts'][(string) $second->id]['accountCapabilities']);
        self::assertNotSame($session['state'], $again['state'], 'a client is told to read the Session again');
    }

    /** A connection with calendars and no mail is an account of its own. */
    public function testAConnectionWithCalendarsIsAnAccountOfItsOwn(): void
    {
        $integration = new Integration($this->user, Provider::CalDav, 'Home server');
        $this->em->persist($integration);

        $calendar              = new Calendar();
        $calendar->usr         = $this->user;
        $calendar->integration = $integration;
        $calendar->name        = 'Family';
        $calendar->role        = CalendarRole::Remote;
        $this->em->persist($calendar);
        $this->em->flush();

        $account = $this->sessions->build($this->user)['accounts']['c' . $integration->id];

        self::assertSame('Home server', $account['name']);
        self::assertSame([Capability::CALENDARS], array_keys($account['accountCapabilities']));
    }

    /**
     * The draft's limits, stated: an event is in exactly one calendar here, and
     * there is no Calendar/set to create one with.
     */
    public function testTheDraftsLimitsAreStated(): void
    {
        $session = $this->sessions->build($this->user);
        $calendars = $session['accounts'][Owner::LOCAL]['accountCapabilities'][Capability::CALENDARS];

        self::assertSame(1, $calendars['maxCalendarsPerEvent']);
        self::assertFalse($calendars['mayCreateCalendar']);
    }
}
