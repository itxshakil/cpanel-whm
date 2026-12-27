<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

/**
 * WHM answered "success" to modifyacct, but its warnings say it refused a
 * change, for example "You cannot change backup settings.". Other changes in
 * the same call may have been made: read the account again to know.
 */
final class AccountChangeRefused extends WhmCommandFailed
{
    public function hint(): string
    {
        return 'WHM may have made the other changes in this call. Read the account again, or send one change at a time.';
    }
}
