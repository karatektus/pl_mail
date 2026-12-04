<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * An AI job that is not started, for a reason the client can show: a JMAP
 * SetError `type` (`notFound`, `forbidden`, `invalidProperties`) and, for the
 * last, a plMail `reason` (`tooShort`, `empty`, `encrypted`, …) and the input
 * properties at fault.
 */
final class AiJobRefused extends \RuntimeException
{
    /**
     * @param list<string> $properties
     */
    public function __construct(
        public readonly string  $type,
        string                  $description,
        public readonly ?string $reason = null,
        public readonly array   $properties = [],
    ) {
        parent::__construct($description);
    }

    /** @param list<string> $properties */
    public static function invalid(string $description, string $reason, array $properties = []): self
    {
        return new self('invalidProperties', $description, $reason, $properties);
    }

    public static function notFound(string $description): self
    {
        return new self('notFound', $description);
    }

    /** @return array<string, mixed> */
    public function toSetError(): array
    {
        $error = ['type' => $this->type, 'description' => $this->getMessage()];

        if (null !== $this->reason) {
            $error['reason'] = $this->reason;
        }

        if ([] !== $this->properties) {
            $error['properties'] = $this->properties;
        }

        return $error;
    }
}
