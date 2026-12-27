<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Queue;

use Closure;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Exceptions\ReadOnlyConnection;

/**
 * Job middleware: fail at once when the connection's settings are wrong or it
 * is read-only. Trying again can't help, and would only delay the alert.
 *
 *     public function middleware(): array
 *     {
 *         return [new FailWhenMisconfigured];
 *     }
 */
final class FailWhenMisconfigured
{
    /**
     * @param  Closure(object): mixed  $next
     */
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (InvalidConfiguration|ReadOnlyConnection $exception) {
            // Only a job with InteractsWithQueue can fail itself.
            if (method_exists($job, 'fail')) {
                $job->fail($exception);
            }

            // Still thrown, so it is reported, and dispatchSync() doesn't look like a success.
            throw $exception;
        }
    }
}
