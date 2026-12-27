<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

/**
 * Accounts::suggestUsername() ran out of attempts without finding a free name.
 */
final class NoUsernameAvailable extends WhmException
{
    public static function after(int $attempts): self
    {
        return new self("No free username was found after {$attempts} attempts.");
    }
}
