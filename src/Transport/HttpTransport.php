<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Transport;

use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Itxshakil\CpanelWhm\Contracts\OpensCpanelSessions;
use Itxshakil\CpanelWhm\Contracts\Transport;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\WhmRequest;

/**
 * Sends calls through Laravel's HTTP client, so Http::fake() and
 * Http::preventStrayRequests() work on it too.
 *
 * The token travels only in the Authorization header. POST bodies are
 * form-encoded (WHM reads parameters as form fields), which keeps passwords
 * out of URLs and therefore out of cURL error messages and server logs.
 *
 * @internal Type-hint Contracts\Transport instead.
 */
final readonly class HttpTransport implements OpensCpanelSessions, Transport
{
    public function __construct(private Factory $http) {}

    public function signedInAs(string $user, Closure $signIn): Transport
    {
        return new CpanelTransport($this->http, $user, $signIn);
    }

    public function send(ConnectionConfig $config, WhmRequest $request): TransportResponse
    {
        // A cPanel account's token works on cPanel's own port only.
        if ($config->isCpanel()) {
            return (new CpanelTransport($this->http, $config->user))->send($config, $request);
        }

        $pending = PendingRequests::make($this->http, $config, $request->timeout)
            ->withHeaders(['Authorization' => "whm {$config->user}:{$config->token}"]);

        $url = $config->endpoint($request->function);
        $params = ['api.version' => 1, ...$request->params];
        $startedAt = hrtime(true);

        $response = PendingRequests::send($config, $request->function, static fn (): Response => $request->method === HttpMethod::Post
            ? PendingRequests::post($pending, $url, $params, $request->json)
            : $pending->get($url, $params));

        $json = $response->json();

        return new TransportResponse(
            status: $response->status(),
            json: is_array($json) ? $json : null,
            body: $response->body(),
            durationMs: (hrtime(true) - $startedAt) / 1_000_000,
        );
    }
}
