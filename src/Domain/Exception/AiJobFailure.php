<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * A job whose model call did not produce an answer. `kind` is from the closed
 * set the web's streams send (OllamaClient::ERROR_*, `no_answer`), never a
 * message: an HTTP client's exception text quotes the request body, and the
 * body here is somebody's mail.
 */
final class AiJobFailure extends \RuntimeException
{
    public function __construct(public readonly string $kind)
    {
        parent::__construct($kind);
    }
}
