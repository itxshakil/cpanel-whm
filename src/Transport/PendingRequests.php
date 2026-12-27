<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Transport;

use Closure;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use SensitiveParameter;

/**
 * What every request to the server shares, whichever port it goes to: the
 * connection's timeouts, TLS checks and error handling.
 *
 * @internal
 */
final class PendingRequests
{
    public static function make(Factory $http, ConnectionConfig $config, ?int $timeout): PendingRequest
    {
        $pending = $http->createPendingRequest()
            ->acceptJson()
            ->timeout($timeout ?? $config->timeout)
            ->connectTimeout($config->connectTimeout);

        if (! $config->verifyTls) {
            $pending = $pending->withoutVerifying();
        } elseif ($config->caBundle !== null) {
            $pending = $pending->withOptions(['verify' => $config->caBundle]);
        }

        // curl checks the pin whether or not the chain is verified, so a server
        // reached by IP with a self-signed certificate can still be trusted.
        if ($config->pinnedPublicKey !== null && defined('CURLOPT_PINNEDPUBLICKEY')) {
            $pending = $pending->withOptions(['curl' => [CURLOPT_PINNEDPUBLICKEY => $config->pinnedPublicKey]]);
        }

        return $pending;
    }

    /**
     * POST the parameters as JSON, as multipart when one is a file, or as a form.
     *
     * @param  array<string, mixed>  $params
     */
    public static function post(PendingRequest $pending, string $url, #[SensitiveParameter] array $params, bool $json): Response
    {
        if ($json) {
            // An empty body must be an object: [] would read as a list.
            return $pending->asJson()->post($url, $params === [] ? (object) [] : $params);
        }

        $files = array_filter($params, static fn (mixed $value): bool => $value instanceof Upload);

        if ($files === []) {
            return $pending->asForm()->post($url, $params);
        }

        foreach ($files as $field => $file) {
            $pending = $pending->attach($field, $file->body(), $file->name());
        }

        return $pending->post($url, array_map(
            static fn (mixed $value): mixed => is_scalar($value) ? (string) $value : $value,
            array_diff_key($params, $files),
        ));
    }

    /**
     * @param  Closure(): Response  $request
     * @param  string|null  $address  the host and port, when they aren't the connection's
     * @param  bool  $signIn  nothing but a login was sent, so a timeout changed nothing
     *
     * @throws WhmConnectionFailed
     */
    public static function send(ConnectionConfig $config, string $function, Closure $request, ?string $address = null, bool $signIn = false): Response
    {
        try {
            return $request();
        } catch (ConnectionException|TransferException $exception) {
            // Older Laravel releases let some Guzzle errors (an empty reply, a
            // receive failure) through unwrapped; both carry the URL and headers.
            throw WhmConnectionFailed::to($config, $function, $exception, $address, $signIn);
        }
    }
}
