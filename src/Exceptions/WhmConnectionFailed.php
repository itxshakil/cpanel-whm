<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\Support\Redactor;
use Throwable;

/**
 * The server could not be reached, or stopped answering: DNS, refused
 * connection, TLS failure or timeout.
 *
 * Usually nothing reached WHM. When the connection was open and WHM did not
 * answer in time, it may have acted anyway; mayHaveReachedServer() says so,
 * and a change should be checked before it is repeated.
 */
final class WhmConnectionFailed extends WhmException
{
    /**
     * cURL errors raised after the request was sent: 18 (a reply cut short), 28 without "Connection"
     * or "Resolving" (a read timeout), 52 (empty reply) and 56 (receive failure).
     */
    private const string AFTER_SENDING = '/cURL error (?:18:|28: (?!Connection|Resolving|SSL connection|Failed to connect)|52:|56:)/i';

    /**
     * Guzzle's words for an answer that isn't valid HTTP.
     */
    private const string UNREADABLE = 'error was encountered while creating the response';

    private function __construct(string $message, private readonly bool $mayHaveReachedServer, ?TransportFailure $previous = null, private readonly string $port = '2087')
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The original exception is not chained: its message and the HTTP request
     * inside it hold the full URL and the Authorization header. A sanitised
     * TransportFailure takes its place, with its class and cURL error number.
     */
    public static function to(ConnectionConfig $config, string $function, ?Throwable $previous = null, ?string $address = null, bool $signIn = false): self
    {
        $original = $previous instanceof Throwable ? $previous->getMessage() : 'connection failed';
        $sanitised = self::sanitise($original);
        $server = $address === null ? "WHM at {$config->host}:{$config->port}" : "cPanel at {$address}";

        return new self(
            str_contains($original, self::UNREADABLE)
                ? "The answer from {$server} to {$function} is not valid HTTP and can't be read."
                : "Could not reach {$server} while calling {$function}: {$sanitised}",
            ! $signIn && (preg_match(self::AFTER_SENDING, $original) === 1 || str_contains($original, self::UNREADABLE)),
            $previous instanceof Throwable
                ? new TransportFailure($previous::class, $sanitised, preg_match('/cURL error (\d+)/i', $original, $match) === 1 ? (int) $match[1] : 0)
                : null,
            $address === null ? (string) $config->port : (string) preg_replace('/^.*:/', '', $address),
        );
    }

    /**
     * The cURL error number behind the failure (28 timeout, 7 refused, 6 DNS, ...), when there was one.
     */
    public function curlError(): ?int
    {
        $previous = $this->getPrevious();

        return $previous instanceof TransportFailure ? $previous->curlError() : null;
    }

    /**
     * cURL messages quote the full URL, query string included. GET parameters can
     * carry anything a caller passed, so the query string is dropped. The path of a
     * cPanel session holds its security token, which is masked.
     */
    public static function sanitise(string $message): string
    {
        return Redactor::redactString((string) preg_replace('/\?\S*/', '?[redacted]', $message));
    }

    /**
     * Whether WHM may have received the call and acted on it before the
     * connection failed. Check before repeating a change such as createacct.
     */
    public function mayHaveReachedServer(): bool
    {
        return $this->mayHaveReachedServer;
    }

    public function publicMessage(): string
    {
        return $this->mayHaveReachedServer
            ? 'The hosting server took too long to answer. Please check whether the change was made before you try again.'
            : 'The hosting server could not be reached. Please try again later.';
    }

    public function hint(): string
    {
        if (str_contains($this->getMessage(), 'is not valid HTTP')) {
            return 'The server ran the call, but something on it wrote into the HTTP headers. For servicestatus, ask for one service at a time: Whm::server()->services(\'httpd\').';
        }

        if ($this->mayHaveReachedServer) {
            return 'WHM did not answer in time, but it may have received the call and acted on it. Check whether the change was made before repeating it; for slow functions, raise the timeout.';
        }

        if (in_array($this->curlError(), [51, 60, 77, 90], true)) {
            return 'The certificate was not trusted. For a self-signed or private one, set WHM_CA_BUNDLE to its file, or WHM_PINNED_PUBLIC_KEY to the pin php artisan whm:doctor prints; both are also keys of the connection.';
        }

        return "Check the host and that port {$this->port} is open to this server (firewall, cPHulk). Run php artisan whm:doctor for a step-by-step check.";
    }
}
