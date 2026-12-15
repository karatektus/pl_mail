<?php

declare(strict_types=1);

namespace App\Jmap\Protocol;

use App\Entity\User\User;
use App\Jmap\Method\MethodRegistry;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\Exception\UnknownCapabilityException;
use App\Jmap\Account\JmapAccounts;
use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Method\JmapMethod;
use App\Security\Policy\RequiresFeature;
use App\Service\Policy\PolicyResolver;
use ReflectionClass;

/**
 * The heart of the server: runs each method call in order, resolving
 * back-references against earlier results, and assembles the response
 * envelope. A failing method call yields an inline error and does not
 * abort the remaining calls.
 */
final class JmapProcessor
{
    public function __construct(
        private readonly MethodRegistry $registry,
        private readonly ReferenceResolver $referenceResolver,
        private readonly JmapAccounts $accounts,
        private readonly PolicyResolver $policies,
    ) {
    }

    public function process(JmapRequest $request, User $user): JmapResponse
    {
        $this->assertCapabilities($request->using);

        $context = new JmapContext($user, $request->createdIds, array_values(array_map('strval', $request->using)));

        foreach ($request->methodCalls as $invocation) {
            $this->processInvocation($invocation, $context);
        }

        return new JmapResponse(
            $context->responses(),
            $this->accounts->sessionState($user),
            $context->createdIds(),
        );
    }

    private function processInvocation(Invocation $invocation, JmapContext $context): void
    {
        $method = $this->registry->get($invocation->name);

        if (null === $method) {
            $context->addResponse($invocation->toError('unknownMethod'));

            return;
        }

        // A method of a feature the person's policy has off answers
        // "forbidden" (RFC 8620 §3.6.2), as the web app answers 403: the
        // apps are a door to the same data, so a switch that only the web
        // app honoured would not be a switch (#596).
        $required = $this->requiredFeature($method);

        if (null !== $required && false === $this->policies->allows($context->user, $required)) {
            $context->addResponse($invocation->toError('forbidden', [
                'description' => sprintf('The "%s" feature is switched off for this account.', $required->value),
            ]));

            return;
        }

        try {
            $arguments = $this->referenceResolver->resolve($invocation->arguments, $context);
            $result = $method->handle($arguments, $context);
            $context->addResponse($invocation->toResult($result));

            foreach ($context->drainImplicitResponses() as [$name, $implicit]) {
                $context->addResponse([$name, $implicit, $invocation->callId]);
            }
        } catch (MethodException $exception) {
            $context->drainImplicitResponses();
            // With its description (RFC 8620 §3.6.2): the sentence the method
            // wrote for a person, which clients show. It used to be dropped
            // here, so a refusal reached the apps as a bare type (#1155).
            $context->addResponse($invocation->toError($exception->errorType, $exception->extra + (
                $exception->getMessage() === $exception->errorType ? [] : ['description' => $exception->getMessage()]
            )));
        }
    }

    private function requiredFeature(JmapMethod $method): ?PolicyKey
    {
        $attributes = new ReflectionClass($method)->getAttributes(RequiresFeature::class);

        return [] === $attributes ? null : $attributes[0]->newInstance()->feature;
    }

    /**
     * @param list<string> $using
     */
    private function assertCapabilities(array $using): void
    {
        foreach ($using as $capability) {
            if (false === in_array($capability, Capability::SUPPORTED, true)) {
                throw new UnknownCapabilityException(sprintf('Capability "%s" is not supported.', $capability));
            }
        }
    }
}
