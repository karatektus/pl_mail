<?php

declare(strict_types=1);

namespace App\Tests\Security\AccessSweep;

use App\Kernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The application with every CSRF token accepted, for the access sweep only
 * (#1091).
 *
 * The sweep asks whether a route lets somebody at a thing that is not theirs.
 * With the real token check in place, a POST without a valid token is refused
 * for the token and looks exactly like a refusal for the person, so every write
 * route would pass whatever its guard did. Replacing the manager at runtime is
 * not enough: controllers are wired to it when the container is compiled. So
 * the replacement is compiled in, into a container of its own (its own cache
 * directory), and no other test ever sees it.
 */
final class SweepKernel extends Kernel
{
    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/' . $this->environment . '_access_sweep';
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // After decoration, so what is replaced is whatever every alias of
        // the token manager ends at, the same-origin decorator included.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach (['security.csrf.token_manager', 'security.csrf.same_origin_token_manager'] as $id) {
                    while ($container->hasAlias($id)) {
                        $id = (string) $container->getAlias($id);
                    }

                    if ($container->hasDefinition($id)) {
                        $container->setDefinition($id, (new Definition(AcceptingCsrfTokenManager::class))->setPublic($container->getDefinition($id)->isPublic()));
                    }
                }
            }
        }, PassConfig::TYPE_BEFORE_REMOVING);
    }
}
