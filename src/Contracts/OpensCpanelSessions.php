<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Contracts;

use Closure;
use Itxshakil\CpanelWhm\Data\LoginSession;

/**
 * A transport that can also talk to cPanel itself, signed in as one account.
 * A transport without this (Whm::fake()) answers those calls like any other.
 *
 * @internal
 */
interface OpensCpanelSessions
{
    /**
     * @param  Closure(): LoginSession  $signIn  asks WHM for a new one-time login
     */
    public function signedInAs(string $user, Closure $signIn): Transport;
}
