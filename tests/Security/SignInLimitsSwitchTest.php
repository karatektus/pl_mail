<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\Security\SwitchableSignInLimiter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The browser suite's switch for the sign-in limits, and that PHPUnit does
 * not get it.
 *
 * compose.test.yaml switches the limits off for the stack, and the PHPUnit
 * tests of the limits run in that same container. If phpunit.dist.xml stopped
 * forcing the variable back to 0, LoginThrottlingTest would fail loudly, but
 * the prelogin limit has no test of its own, so it is counted out here.
 */
final class SignInLimitsSwitchTest extends KernelTestCase
{
    private const array SIGN_IN_LIMITERS = [
        'limiter.login_prelogin',
        'limiter.login_ip',
        'limiter.login_user_ip',
        'limiter.login_user',
        'limiter.two_factor_code',
    ];

    public function testPhpUnitRunsWithTheRealLimits(): void
    {
        $container = static::getContainer();

        foreach (self::SIGN_IN_LIMITERS as $id) {
            $factory = $container->get($id);

            self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

            self::assertNotInstanceOf(NoLimiter::class, $factory->create('switch-probe'), $id . ' is switched off in PHPUnit');
        }
    }

    public function testOffLetsEverythingThrough(): void
    {
        $real = static::getContainer()->get('limiter.login_prelogin');

        self::assertInstanceOf(RateLimiterFactoryInterface::class, $real);

        $limiter = (new SwitchableSignInLimiter($real, true))->create('switch-probe-off');

        for ($i = 0; $i < 100; ++$i) {
            self::assertTrue($limiter->consume()->isAccepted());
        }
    }
}
