<?php

declare(strict_types=1);

namespace App\Tests\Support\Security;

use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A sign-in limiter the browser suite can switch off.
 *
 * Every Playwright spec signs in from 127.0.0.1, hundreds of times per shard,
 * and none of them is about the limits. With the limits on, a shard that signs
 * in often enough is refused ("Too many sign-in attempts from here"), and one
 * real failure becomes many: each failed test restarts its worker, which signs
 * in again, until the account is locked out and every later spec fails at
 * login().
 *
 * Wired in config/services.yaml under `when@test` around each sign-in limiter,
 * so nothing outside the test environment can be switched off by a variable.
 * compose.test.yaml sets TEST_SIGN_IN_LIMITS_OFF for the stack the browser
 * suite runs against; phpunit.dist.xml forces it back to 0, because the
 * PHPUnit tests of the limits (LoginThrottlingTest, TwoFactorThrottleTest)
 * are there to prove the real configuration is active.
 */
final readonly class SwitchableSignInLimiter implements RateLimiterFactoryInterface
{
    public function __construct(
        private RateLimiterFactoryInterface $inner,
        private bool                        $off,
    ) {
    }

    public function create(?string $key = null): LimiterInterface
    {
        return $this->off ? new NoLimiter() : $this->inner->create($key);
    }
}
