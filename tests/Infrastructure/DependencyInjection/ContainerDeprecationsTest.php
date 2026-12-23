<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\DependencyInjection;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Building the container is free of deprecations.
 *
 * They are raised while the configuration is read and the services are wired,
 * which happens once, before the first test: no test triggers them, so PHPUnit
 * cannot fail on them. Symfony keeps them beside the compiled container, and
 * `debug:container --deprecations` prints this same file.
 */
final class ContainerDeprecationsTest extends KernelTestCase
{
    /**
     * Announced for Symfony 9.0 and left until then on purpose; why is beside
     * the route in config/packages/messenger.yaml.
     */
    private const string UNSIGNED_MAINTENANCE = 'RunCommandMessage" to the "maintenance" transport is deprecated';

    public function testTheContainerBuildsWithoutDeprecations(): void
    {
        $container = self::bootKernel()->getContainer();
        $log       = sprintf(
            '%s/%sDeprecations.log',
            $container->getParameter('kernel.build_dir'),
            $container->getParameter('kernel.container_class'),
        );

        self::assertFileExists($log);

        $messages = array_column(unserialize((string) file_get_contents($log)), 'message');

        self::assertSame([], array_values(array_filter(
            $messages,
            static fn (string $message): bool => false === str_contains($message, self::UNSIGNED_MAINTENANCE),
        )));
    }
}
