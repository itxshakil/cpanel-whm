<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Api\WhmApi;
use Itxshakil\CpanelWhm\Contracts\OpensCpanelSessions;
use Itxshakil\CpanelWhm\Contracts\Transport;
use Itxshakil\CpanelWhm\Contracts\WhmClient as WhmClientContract;
use Itxshakil\CpanelWhm\Data\LoginSession;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Events\WhmFunctionSucceeded;
use Itxshakil\CpanelWhm\Events\WhmRequestFailed;
use Itxshakil\CpanelWhm\Events\WhmRequestSending;
use Itxshakil\CpanelWhm\Events\WhmResponseReceived;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Exceptions\ReadOnlyConnection;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmAuthenticationFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmCommandFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Modules\Accounts;
use Itxshakil\CpanelWhm\Modules\Backups;
use Itxshakil\CpanelWhm\Modules\CpanelUser;
use Itxshakil\CpanelWhm\Modules\Dns;
use Itxshakil\CpanelWhm\Modules\Domains;
use Itxshakil\CpanelWhm\Modules\FeatureLists;
use Itxshakil\CpanelWhm\Modules\Packages;
use Itxshakil\CpanelWhm\Modules\Quotas;
use Itxshakil\CpanelWhm\Modules\Resellers;
use Itxshakil\CpanelWhm\Modules\Server;
use Itxshakil\CpanelWhm\Modules\Sessions;
use Itxshakil\CpanelWhm\Modules\Ssl;
use Itxshakil\CpanelWhm\Modules\Suspensions;
use Itxshakil\CpanelWhm\Modules\Tokens;
use Itxshakil\CpanelWhm\Modules\Transfers;
use Itxshakil\CpanelWhm\Modules\Usage;
use Itxshakil\CpanelWhm\Support\Changes;
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\Support\FunctionCatalog;
use Itxshakil\CpanelWhm\Support\Params;
use Itxshakil\CpanelWhm\Support\UsernameRules;
use Itxshakil\CpanelWhm\Transport\HttpTransport;
use Itxshakil\CpanelWhm\Transport\TransportResponse;
use SensitiveParameter;
use Throwable;

final class WhmClient implements WhmClientContract
{
    /**
     * Read-only functions whose answer must always be current: whether a
     * username is free is checked right before an account is created, and the
     * status of a running job is polled until it changes.
     *
     * @var list<string>
     */
    private const array NEVER_CACHED = [
        'verify_new_username',
        'get_pkgacct_session_state',
        'get_transfer_session_state',
        'restore_queue_state',
    ];

    /**
     * Functions that routinely outlast the default timeout: createacct sets up
     * DNS, mail and DKIM, and terminatereseller removes every account a reseller
     * owns. A call that times out may still be running on the server, so every
     * path gets these floors, not just the modules.
     *
     * @var array<string, int>
     */
    public const array MINIMUM_TIMEOUTS = [
        'createacct' => 120,
        'terminatereseller' => 600,
    ];

    /**
     * @var array<class-string, object>
     */
    private array $modules = [];

    private ?WhmApi $api = null;

    /**
     * @param  int|DateInterval|DateTimeInterface|null  $cacheTtl  set by cache(); null means no caching
     */
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly Transport $transport,
        private readonly ?Dispatcher $events = null,
        private readonly ?CacheFactory $cache = null,
        private readonly int|DateInterval|DateTimeInterface|null $cacheTtl = null,
        private readonly ?string $cacheStore = null,
        private readonly string $cachePrefix = 'cpanel-whm',
        private readonly ?HttpMethod $httpMethod = null,
    ) {}

    /**
     * Without this a dump would walk into the event dispatcher, and through it
     * print the whole application, config and token included.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['config' => $this->config, 'transport' => $this->transport::class];
    }

    /**
     * A client without Laravel, for a plain PHP script or another framework:
     *
     *     $whm = WhmClient::connect(['host' => 'server.example.com', 'token' => $token]);
     *
     * The array takes the same keys as a connection in config/cpanel-whm.php.
     * In a Laravel app use Whm::build(), which adds events, caching and Whm::fake().
     *
     * @param  array<string, mixed>  $config
     *
     * @throws InvalidConfiguration
     */
    public static function connect(#[SensitiveParameter] array $config, string $name = 'main', ?Dispatcher $events = null, ?CacheFactory $cache = null): self
    {
        return new self(ConnectionConfig::fromArray($name, $config), new HttpTransport(new HttpFactory), $events, $cache);
    }

    public function call(string $function, #[SensitiveParameter] array $params = [], ?HttpMethod $method = null, ?int $timeout = null): WhmResponse
    {
        $params = Params::normalise($params);

        return $this->run($function, $params, HttpMethod::for($function, $params, $this->httpMethod ?? $method), $timeout, false);
    }

    public function callJson(string $function, #[SensitiveParameter] array $body = [], ?int $timeout = null): WhmResponse
    {
        array_walk_recursive($body, static function (mixed $value, int|string $key): void {
            if ($value instanceof Upload) {
                throw new InvalidArgumentException("[{$key}] is a file, and a JSON body can't carry one. Use call() or uapi().");
            }
        });

        return $this->run($function, $body, HttpMethod::Post, $timeout, true);
    }

    public function signedInAs(string $user): static
    {
        // A cPanel token is signed in as its account already.
        if ($this->config->isCpanel()) {
            return $this;
        }

        // Signing in makes a session on the server. Said here, so a fake refuses it too.
        if ($this->config->readOnly) {
            throw ReadOnlyConnection::refuses($this->config->name, 'create_user_session');
        }

        // A fake answers every call itself.
        if (! $this->transport instanceof OpensCpanelSessions) {
            return $this;
        }

        $user = UsernameRules::normalise($user);

        return $this->with(transport: $this->transport->signedInAs($user, fn (): LoginSession => $this->withoutCache()->sessions()->create($user)));
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws WhmException
     */
    private function run(string $function, #[SensitiveParameter] array $params, HttpMethod $method, ?int $timeout, bool $json): WhmResponse
    {
        if ($this->config->isCpanel() && ! in_array($function, ['uapi_cpanel', 'cpanel'], true)) {
            throw InvalidConfiguration::needsWhm($this->config->name, $function);
        }

        // Before anything else, so no path (batches, raw calls, sessions) gets around it.
        if ($this->config->readOnly && Changes::made($function, $params)) {
            throw ReadOnlyConnection::refuses($this->config->name, $function);
        }

        $readOnly = FunctionCatalog::isReadOnly($function);

        // An explicit $timeout is the caller's choice and wins.
        if ($timeout === null && isset(self::MINIMUM_TIMEOUTS[$function])) {
            $timeout = max(self::MINIMUM_TIMEOUTS[$function], $this->config->timeout);
        }

        if ($readOnly && $this->cacheTtl !== null && $this->cache instanceof CacheFactory && ! in_array($function, self::NEVER_CACHED, true)) {
            $store = $this->cache->store($this->cacheStore);
            // Sorted, so the same call with its parameters in another order hits the same entry.
            $sorted = $params;
            ksort($sorted);
            $key = $this->cacheKeyPrefix($store).':'.$function.':'.hash('xxh128', serialize($sorted));
            $cached = $store->get($key);

            if (is_array($cached) && is_array($cached['data'] ?? null) && is_array($cached['metadata'] ?? null) && is_int($cached['status'] ?? null)) {
                return new WhmResponse($cached['data'], $cached['metadata'], $cached['status']);
            }

            $response = $this->send($function, $params, $method, $timeout, $readOnly, $json);
            // An array: Laravel 13 apps don't read objects back from the cache by default.
            $store->put($key, ['data' => $response->data, 'metadata' => $response->metadata, 'status' => $response->status], $this->cacheTtl);

            return $response;
        }

        try {
            $response = $this->send($function, $params, $method, $timeout, $readOnly, $json);
        } catch (WhmConnectionFailed $whmConnectionFailed) {
            // The change may have been made: what is cached can't be trusted.
            if ($whmConnectionFailed->mayHaveReachedServer() && Changes::made($function, $params)) {
                $this->flushAfterChange();
            }

            throw $whmConnectionFailed;
        }

        // A change makes this server's cached reads stale (a new account, a suspension, ...).
        // WHM has already made the change by now. A cache store that is down must
        // not turn it into a failure, or the caller retries a change that worked.
        if (Changes::made($function, $params)) {
            $this->flushAfterChange();
        }

        // A batch fires one per successful command instead; see WhmBatch::send().
        if ($function !== 'batch' && Changes::made($function, $params)) {
            $request = new WhmRequest($this->config->name, $function, $params);
            $this->events?->dispatch(new WhmFunctionSucceeded($request->connection, $function, $request->redactedParams(), $request->redactedResponse($response)));
        }

        return $response;
    }

    /**
     * flushCache(), except that a cache store that is down is only reported.
     */
    private function flushAfterChange(): void
    {
        try {
            $this->flushCache();
        } catch (Throwable $throwable) {
            // report() exists in Laravel only.
            if (function_exists('report')) {
                report($throwable);
            }
        }
    }

    public function flushCache(): void
    {
        if (! $this->cache instanceof CacheFactory) {
            return;
        }

        // Bumping a generation number drops every cached read for this server at
        // once, on any cache store, without knowing the keys.
        $store = $this->cache->store($this->cacheStore);

        // The database store can't increment a key that isn't there.
        $store->add($this->generationKey(), 0);
        $store->increment($this->generationKey());
    }

    public function cache(int|DateInterval|DateTimeInterface $ttl, ?string $store = null): static
    {
        if (! $this->cache instanceof CacheFactory) {
            throw new InvalidConfiguration('Whm::cache() needs Laravel\'s cache; this client was built without it.');
        }

        return $this->with(cacheTtl: $ttl, cacheStore: $store);
    }

    public function withoutCache(): static
    {
        return $this->cacheTtl === null
            ? $this
            : $this->with(cached: false);
    }

    public function withoutRetries(): static
    {
        return $this->with(config: $this->config->withoutRetries());
    }

    public function withHttpMethod(HttpMethod $method): static
    {
        return $this->with(httpMethod: $method);
    }

    public function timeout(int $seconds, ?int $connect = null): static
    {
        return $this->with(config: $this->config->withTimeouts($seconds, $connect));
    }

    public function dispatch(object $event): void
    {
        $this->events?->dispatch($event);
    }

    public function accounts(): Accounts
    {
        return $this->module(Accounts::class);
    }

    public function suspensions(): Suspensions
    {
        return $this->module(Suspensions::class);
    }

    public function packages(): Packages
    {
        return $this->module(Packages::class);
    }

    public function quotas(): Quotas
    {
        return $this->module(Quotas::class);
    }

    public function sessions(): Sessions
    {
        return $this->module(Sessions::class);
    }

    public function server(): Server
    {
        return $this->module(Server::class);
    }

    public function dns(): Dns
    {
        return $this->module(Dns::class);
    }

    public function domains(): Domains
    {
        return $this->module(Domains::class);
    }

    public function usage(): Usage
    {
        return $this->module(Usage::class);
    }

    public function backups(): Backups
    {
        return $this->module(Backups::class);
    }

    public function resellers(): Resellers
    {
        return $this->module(Resellers::class);
    }

    public function ssl(): Ssl
    {
        return $this->module(Ssl::class);
    }

    public function tokens(): Tokens
    {
        return $this->module(Tokens::class);
    }

    public function featureLists(): FeatureLists
    {
        return $this->module(FeatureLists::class);
    }

    public function transfers(): Transfers
    {
        return $this->module(Transfers::class);
    }

    public function api(): WhmApi
    {
        return $this->api ??= new WhmApi($this);
    }

    public function batch(): WhmBatch
    {
        return new WhmBatch($this);
    }

    public function asUser(string $user): CpanelUser
    {
        return new CpanelUser($this, $user);
    }

    public function config(): ConnectionConfig
    {
        return $this->config;
    }

    /**
     * A copy with some properties changed. Every copy goes through here, so a
     * new property only has to be carried over in one place.
     */
    private function with(
        ?ConnectionConfig $config = null,
        ?Transport $transport = null,
        int|DateInterval|DateTimeInterface|null $cacheTtl = null,
        ?string $cacheStore = null,
        ?HttpMethod $httpMethod = null,
        bool $cached = true,
    ): static {
        return new self(
            $config ?? $this->config,
            $transport ?? $this->transport,
            $this->events,
            $this->cache,
            $cached ? $cacheTtl ?? $this->cacheTtl : null,
            $cacheStore ?? $this->cacheStore,
            $this->cachePrefix,
            $httpMethod ?? $this->httpMethod,
        );
    }

    /**
     * The server and user are part of the key, so two apps or tenants that
     * reuse a connection name never read each other's answers. The generation
     * changes on every flushCache().
     */
    private function cacheKeyPrefix(Repository $store): string
    {
        $generation = $store->get($this->generationKey());

        return $this->cachePrefix.':'.$this->config->name.':'.$this->serverHash().':g'.(is_numeric($generation) ? (int) $generation : 0);
    }

    private function generationKey(): string
    {
        return $this->cachePrefix.':'.$this->config->name.':'.$this->serverHash().':generation';
    }

    private function serverHash(): string
    {
        return hash('xxh128', $this->config->baseUrl().'|'.$this->config->user);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function module(string $class): object
    {
        $module = $this->modules[$class] ??= new $class($this);

        assert($module instanceof $class);

        return $module;
    }

    /**
     * Send once, or, for read-only functions, retry after a connection error
     * or an HTTP 5xx. A function that changes something is never repeated.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws WhmException
     */
    private function send(string $function, #[SensitiveParameter] array $params, HttpMethod $method, ?int $timeout, bool $readOnly, bool $json): WhmResponse
    {
        $attempts = $readOnly ? 1 + $this->config->retries : 1;

        for ($attempt = 1; ; $attempt++) {
            $request = new WhmRequest($this->config->name, $function, $params, $method, $timeout, $json);

            try {
                return $this->attempt($request);
            } catch (WhmException $exception) {
                $retryable = $exception instanceof WhmConnectionFailed
                    || ($exception instanceof WhmHttpError && $exception->status() >= 500);

                // WhmRequestFailed is for the failure the caller gets, not for an
                // attempt a retry is about to make up for: listeners and the
                // request log would otherwise report reads that succeeded.
                if (! $retryable || $attempt >= $attempts) {
                    // A failed batch carries the other commands' results, new tokens included.
                    $this->events?->dispatch(new WhmRequestFailed($request->redacted(), $exception->redacted()));

                    throw $exception;
                }

                if ($this->config->retryDelayMs > 0) {
                    usleep($this->config->retryDelayMs * 1000 * $attempt);
                }
            }
        }
    }

    /**
     * @throws WhmException
     */
    private function attempt(WhmRequest $request): WhmResponse
    {
        // Listeners get redacted copies: events end up in Telescope, queued
        // listeners and logs, none of which may see a password or a new token.
        $this->events?->dispatch(new WhmRequestSending($request->redacted()));

        $raw = $this->transport->send($this->config, $request);
        $response = $this->interpret($request, $raw);

        $this->events?->dispatch(new WhmResponseReceived($request->redacted(), $request->redactedResponse($response), $raw->durationMs));

        return $response;
    }

    /**
     * @throws WhmException
     */
    private function interpret(WhmRequest $request, TransportResponse $raw): WhmResponse
    {
        $json = $raw->json;
        $reason = is_array($json) ? $this->reasonFrom($json) : null;

        if ($raw->status === 401 || $raw->status === 403) {
            throw WhmAuthenticationFailed::forStatus($raw->status, $request->function, $reason, $raw->body);
        }

        if ($raw->status >= 400) {
            throw WhmHttpError::forStatus($raw->status, $request->function, $reason, $raw->body);
        }

        if ($json === null) {
            throw WhmHttpError::notJson($raw->status, $request->function, $raw->body);
        }

        // "cpanel" is the one function WHM answers without its own envelope: the inner
        // function's answer is all there is, and guardInnerCall() reads whether it failed.
        if ($request->function === 'cpanel' && ! isset($json['metadata']) && (is_array($json['cpanelresult'] ?? null) || is_array($json['result'] ?? null))) {
            $json = ['data' => $json, 'metadata' => ['command' => 'cpanel', 'result' => 1, 'reason' => 'OK', 'version' => 1]];
        }

        $response = WhmResponse::fromArray($json, $raw->status);

        // WHM marks a whole batch failed when one of its commands failed, but
        // still answers every command. That is a batch that ran: its failures
        // belong to BatchResults, not to a failed request.
        $isBatchWithResults = $request->function === 'batch' && is_array($response->get('result'));

        if ($response->failed() && ! $isBatchWithResults) {
            throw WhmCommandFailed::classify($request->function, $response);
        }

        $this->guardInnerCall($request, $response);

        return $response;
    }

    /**
     * The inner cPanel function of uapi_cpanel and cpanel is checked for every
     * caller, including raw Whm::call().
     *
     * @throws UapiCallFailed
     */
    private function guardInnerCall(WhmRequest $request, WhmResponse $response): void
    {
        $failure = UapiCallFailed::fromInnerCall($request->function, $request->params, $response);

        if ($failure instanceof UapiCallFailed) {
            throw $failure;
        }
    }

    /**
     * @param  array<array-key, mixed>  $json
     */
    private function reasonFrom(array $json): ?string
    {
        // Same order as WhmResponse::reason(): metadata.reason, then data.reason.
        foreach (['metadata', 'data'] as $section) {
            $reason = is_array($json[$section] ?? null) ? ($json[$section]['reason'] ?? null) : null;

            if (is_string($reason) && $reason !== '') {
                return $reason;
            }
        }

        return null;
    }
}
