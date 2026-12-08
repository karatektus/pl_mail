<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Protocol;

use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;

/**
 * A feature switched off by policy is switched off for the apps too (#596):
 * the method answers "forbidden" rather than its result.
 */
final class FeaturePolicyTest extends JmapTestCase
{
    public function testAMethodOfASwitchedOffFeatureIsForbidden(): void
    {
        $container = self::getContainer();
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $container->get(PolicyEditor::class)->set(PolicyKey::Templates, PolicyKey::OFF, null, $this->user);

        $response = $this->call('Template/get');

        self::assertSame('error', $response[0]);
        self::assertSame('forbidden', $response[1]['type']);
    }

    public function testWithTeamFeaturesOffThePolicyDoesNotApply(): void
    {
        $container = self::getContainer();
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $container->get(PolicyEditor::class)->set(PolicyKey::Templates, PolicyKey::OFF, null, $this->user);
        $container->get(InstanceSwitches::class)->setTeamFeatures(false);
        $container->get(PolicyResolver::class)->reset();

        self::assertSame('Template/get', $this->call('Template/get')[0]);
    }

    public function testCreatingALabelIsRefusedWhileLabelsAreOff(): void
    {
        $container = self::getContainer();
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $container->get(PolicyEditor::class)->set(PolicyKey::Labels, PolicyKey::OFF, null, $this->user);

        $response = $this->call('Mailbox/set', [
            'accountId' => $this->accountId(),
            'create'    => ['n' => ['name' => 'Projects']],
        ], [Capability::MAIL]);

        self::assertSame('Mailbox/set', $response[0]);
        self::assertArrayHasKey('n', $response[1]['notCreated']);
        self::assertSame('forbidden', $response[1]['notCreated']['n']['type']);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $using
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, array $arguments = [], array $using = [Capability::TEMPLATES]): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, ...$using],
            'methodCalls' => [[$method, $arguments, 'c']],
        ]), $this->user);

        return $response->methodResponses[0];
    }
}
