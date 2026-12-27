<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Transport;

use Closure;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Contracts\Transport;
use Itxshakil\CpanelWhm\Data\LoginSession;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\WhmRequest;
use SensitiveParameter;

/**
 * Sends UAPI and cPanel API 2 calls straight to cPanel instead of through WHM,
 * signed in with a one-time session or with the account's own API token.
 * cPanel takes file uploads and JSON bodies only this way.
 *
 * It takes the same uapi_cpanel and cpanel requests WHM does and answers in
 * WHM's envelope, so events, errors and typed results work the same.
 *
 * The session's address is a login. It stays in this object: it is not dumped,
 * and errors name the server and the function only.
 *
 * @internal Use Whm::asUser($user)->session() or Whm::cpanel().
 */
final class CpanelTransport implements Transport
{
    private ?string $sessionBase = null;

    private ?CookieJar $cookies = null;

    /**
     * @param  (Closure(): LoginSession)|null  $signIn  null signs in with the connection's token
     */
    public function __construct(
        private readonly Factory $http,
        private readonly string $user,
        private readonly ?Closure $signIn = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['user' => $this->user, 'signedIn' => $this->sessionBase !== null];
    }

    public function send(ConnectionConfig $config, WhmRequest $request): TransportResponse
    {
        [$path, $params, $isUapi] = $this->target($config, $request);
        $startedAt = hrtime(true);

        $response = $this->post($config, $request, $path, $params);

        // The session ended (15 idle minutes): an error, or a redirect to the
        // login page. cPanel refused the call before running
        // it, so signing in again and repeating it is safe, even for a change.
        if ($this->signIn instanceof Closure && in_array($response->status(), [301, 302, 303, 307, 401, 403], true)) {
            $this->sessionBase = null;
            $response = $this->post($config, $request, $path, $params);
        }

        $json = $response->json();

        return new TransportResponse(
            status: $response->status(),
            json: is_array($json) ? self::envelope($json, $isUapi, $response->successful()) : null,
            body: $response->body(),
            durationMs: (hrtime(true) - $startedAt) / 1_000_000,
        );
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: bool} path, parameters, whether it is UAPI
     */
    private function target(ConnectionConfig $config, WhmRequest $request): array
    {
        $params = $request->params;
        $userKey = match ($request->function) {
            'uapi_cpanel' => 'cpanel.user',
            'cpanel' => 'cpanel_jsonapi_user',
            default => throw InvalidConfiguration::needsWhm($config->name, $request->function),
        };

        // This login can only act as its own account.
        if (($params[$userKey] ?? null) !== $this->user) {
            throw new InvalidArgumentException("This cPanel login belongs to [{$this->user}] and can't run a function as another account.");
        }

        if ($request->function === 'cpanel') {
            return ['json-api/cpanel', $params, false];
        }

        $names = [];

        foreach (['cpanel.module', 'cpanel.function'] as $key) {
            $name = $params[$key] ?? null;

            // Both go into the URL's path.
            if (! is_string($name) || preg_match('/^\w+$/D', $name) !== 1) {
                throw new InvalidArgumentException('A UAPI module and function name can only hold letters, numbers and underscores.');
            }

            $names[] = $name;
        }

        unset($params['cpanel.user'], $params['cpanel.module'], $params['cpanel.function']);

        return ['execute/'.implode('/', $names), $params, true];
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws WhmException
     */
    private function post(ConnectionConfig $config, WhmRequest $request, string $path, #[SensitiveParameter] array $params): Response
    {
        [$pending, $base] = $this->signIn instanceof Closure
            ? $this->session($config, $request, $this->signIn)
            : [
                PendingRequests::make($this->http, $config, $request->timeout)->withHeaders(['Authorization' => "cpanel {$config->user}:{$config->token}"]),
                $config->baseUrl(),
            ];

        return PendingRequests::send($config, $request->function, static fn (): Response => PendingRequests::post($pending, "{$base}/{$path}", $params, $request->json), self::address($base));
    }

    /**
     * @param  Closure(): LoginSession  $signIn
     * @return array{0: PendingRequest, 1: string}
     *
     * @throws WhmException
     */
    private function session(ConnectionConfig $config, WhmRequest $request, Closure $signIn): array
    {
        if ($this->sessionBase === null || ! $this->cookies instanceof CookieJar) {
            [$this->sessionBase, $this->cookies] = $this->open($config, $signIn());
        }

        return [
            // A redirect here means the login page, not an answer.
            PendingRequests::make($this->http, $config, $request->timeout)->withoutRedirecting()->withOptions(['cookies' => $this->cookies]),
            $this->sessionBase,
        ];
    }

    /**
     * Exchange the one-time address for a session cookie.
     *
     * @return array{0: string, 1: CookieJar}
     *
     * @throws WhmConnectionFailed
     * @throws WhmHttpError
     */
    private function open(ConnectionConfig $config, LoginSession $session): array
    {
        $url = parse_url($session->url);
        $token = $session->securityToken;
        $scheme = $config->usesTls() ? 'https' : 'http';
        $port = $scheme === 'https' ? 2083 : 2082;

        if (! is_array($url) || $token === null || preg_match('#^/cpsess\d+$#D', $token) !== 1
            || ($url['scheme'] ?? null) !== $scheme || ($url['port'] ?? $port) !== $port) {
            throw WhmHttpError::noSession($this->user);
        }

        // Only the path is taken from WHM's answer. The login and everything sent
        // with it go to the host this connection was set up for, and nowhere else.
        $base = "{$scheme}://{$config->host}:{$port}";
        $login = $base.($url['path'] ?? '/').(isset($url['query']) ? "?{$url['query']}" : '');
        $cookies = new CookieJar;

        $response = PendingRequests::send($config, 'cPanel sign-in', fn (): Response => PendingRequests::make($this->http, $config, null)
            ->withoutRedirecting()
            ->withOptions(['cookies' => $cookies])
            ->get($login), self::address($base), true);

        if ($response->status() >= 400) {
            throw WhmHttpError::noSession($this->user, $response->status());
        }

        return [$base.$token, $cookies];
    }

    /**
     * The host and port only: the rest of a session's address is a login.
     */
    private static function address(#[SensitiveParameter] string $url): string
    {
        $parts = parse_url($url);

        return is_array($parts) ? ($parts['host'] ?? '').':'.($parts['port'] ?? 443) : 'cPanel';
    }

    /**
     * @param  array<array-key, mixed>  $json
     * @return array<array-key, mixed>
     */
    private static function envelope(array $json, bool $isUapi, bool $ok): array
    {
        // An HTTP error's JSON is left as it is: the client reads its reason.
        if (! $ok) {
            return $json;
        }

        // Older cPanel versions put the UAPI answer under "result".
        $inner = $isUapi ? ['uapi' => is_array($json['result'] ?? null) ? $json['result'] : $json] : $json;

        return ['data' => $inner, 'metadata' => ['result' => 1, 'reason' => 'OK', 'version' => 1]];
    }
}
