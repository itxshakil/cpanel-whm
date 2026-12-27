<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

/**
 * The connection is read-only ('read_only' => true) and the call would have
 * changed something. Nothing was sent.
 */
final class ReadOnlyConnection extends WhmException
{
    public static function refuses(string $connection, string $function): self
    {
        return new self("WHM connection [{$connection}] is read-only, so [{$function}] was not sent.");
    }

    public function publicMessage(): string
    {
        return 'Changes are switched off here.';
    }

    public function hint(): string
    {
        return "Set 'read_only' => false on the connection to allow changes. A function this package doesn't know counts as a change.";
    }
}
