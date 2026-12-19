<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Session;

use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;
use App\Twig\SenderAvatarExtension;

/**
 * An account's colour reaches the apps (pl_mail_android#132).
 *
 * The web paints each account's dot and row mark from Account::$colorIndex,
 * or from the user's own Account::$customColor, and the Android app — told
 * neither — hashed a colour of its own. An account the user had made orange
 * here was blue on the phone. The Session now carries the colour on every
 * account, as hexes under its own vendor capability (Capability::ACCOUNT):
 *
 * - a palette colour arrives as the light and the dark shade the web paints;
 * - the user's own colour arrives as itself, for both themes;
 * - the hexes are the ones the Tailwind classes paint, entry for entry.
 */
final class AccountColourCapabilityTest extends JmapTestCase
{
    public function testAPaletteColourArrivesInBothShades(): void
    {
        $this->account->colorIndex  = 2;
        $this->account->customColor = null;

        self::assertSame(
            ['color' => '#1d4ed8', 'darkColor' => '#60a5fa', 'managed' => false, 'hidden' => false, 'shared' => false],
            $this->appearance(),
        );
    }

    public function testTheUsersOwnColourIsOneColourForBothThemes(): void
    {
        $this->account->customColor = '#FF8800';

        self::assertSame(
            ['color' => '#ff8800', 'darkColor' => '#ff8800', 'managed' => false, 'hidden' => false, 'shared' => false],
            $this->appearance(),
        );
    }

    /** Advertised as every capability is, so a client copying it into "using" is not refused. */
    public function testItIsAdvertisedAndMayBeDeclared(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertArrayHasKey(Capability::ACCOUNT, $session['capabilities']);
        self::assertContains(Capability::ACCOUNT, Capability::SUPPORTED);
    }

    /**
     * DOT_TONES has to stay literal classes for Tailwind's scanner, so the
     * hexes are written twice. This is what keeps the two copies one palette.
     */
    public function testTheShadesAreTheHexesTheWebPaints(): void
    {
        $tones = SenderAvatarExtension::dotTones();

        self::assertCount(count($tones), SenderAvatarExtension::ACCOUNT_SHADES);

        foreach (SenderAvatarExtension::ACCOUNT_SHADES as $index => $shades) {
            self::assertSame(
                sprintf('bg-[%s] dark:bg-[%s]', $shades['light'], $shades['dark']),
                $tones[$index],
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function appearance(): array
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        return $session['accounts'][$this->accountId()]['accountCapabilities'][Capability::ACCOUNT];
    }
}
