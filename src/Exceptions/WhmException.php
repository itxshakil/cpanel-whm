<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

use RuntimeException;

/**
 * Base class for every error this package throws. Catch it to handle all of them.
 *
 * Messages never contain the API token, passwords or request query strings.
 */
abstract class WhmException extends RuntimeException
{
    /**
     * What to do next, in one or two sentences, when there is something useful to say.
     */
    public function hint(): ?string
    {
        return null;
    }

    /**
     * A message you can show to your own customers. This package never names the
     * server, the connection or a function in it; use getMessage() for logs. Only
     * UapiCallFailed passes on cPanel's own words, which it writes for the account's user.
     */
    public function publicMessage(): string
    {
        return 'The hosting server could not complete this request. Please try again later.';
    }

    /**
     * A copy that is safe to hand to event listeners and logs. Exceptions that
     * carry no WHM output return themselves; the others mask secrets in it.
     */
    public function redacted(): static
    {
        return $this;
    }
}
