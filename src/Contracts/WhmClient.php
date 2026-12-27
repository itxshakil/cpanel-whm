<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Contracts;

use DateInterval;
use DateTimeInterface;
use Itxshakil\CpanelWhm\Api\WhmApi;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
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
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\WhmBatch;
use Itxshakil\CpanelWhm\WhmResponse;
use SensitiveParameter;

/**
 * One WHM server. Inject this interface; Whm::fake() swaps what is behind it.
 */
interface WhmClient
{
    /**
     * Call any WHM API 1 function. Throws on connection errors, HTTP errors and
     * when WHM reports failure (metadata.result = 0).
     *
     * Null values are left out, booleans are sent as 1/0, backed enums as their
     * value and lists as WHM's repeated parameters (name, name-1, name-2, ...).
     * Nested arrays, dates and other objects are refused with an
     * InvalidArgumentException. Read-only functions are retried after a
     * connection error or HTTP 5xx.
     *
     * Without a $method the call uses the one cPanel documents for the function
     * (POST for undocumented ones). Parameters that hold a secret (password,
     * token, passphrase, ...) are always sent as POST.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws WhmException
     */
    public function call(string $function, #[SensitiveParameter] array $params = [], ?HttpMethod $method = null, ?int $timeout = null): WhmResponse;

    /**
     * Call a function that takes a JSON body, such as php_fpm_config_set. Nested
     * arrays are sent as they are, and nulls are kept.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws WhmException
     */
    public function callJson(string $function, #[SensitiveParameter] array $body = [], ?int $timeout = null): WhmResponse;

    /**
     * A copy of this client that sends UAPI and cPanel API 2 calls straight to
     * cPanel, signed in as the account. Use Whm::asUser($user)->session(), which
     * gives you the typed account modules on top of it.
     *
     * @internal
     */
    public function signedInAs(string $user): static;

    /**
     * A copy of this client that caches read-only calls for $ttl:
     * Whm::cache(300)->accounts()->list(). Calls that change something are never cached.
     */
    public function cache(int|DateInterval|DateTimeInterface $ttl, ?string $store = null): static;

    /**
     * A copy of this client that always asks WHM, for reads that a change
     * depends on (a DNS zone's serial, for example).
     */
    public function withoutCache(): static;

    /**
     * Forget every cached read for this server and user. Calls that change
     * something do this on their own; use it after a change made elsewhere
     * (WHM's UI, another app).
     */
    public function flushCache(): void;

    /**
     * A copy of this client that makes one attempt per call, for probes such
     * as health checks that time a single request.
     */
    public function withoutRetries(): static;

    /**
     * A copy of this client with other timeouts, in seconds, for callers that
     * must not wait as long as provisioning does (a status page, a health check):
     * Whm::timeout(5, connect: 2)->server()->version(). A per-call $timeout
     * still wins, and createacct still gets at least Accounts::CREATE_TIMEOUT.
     */
    public function timeout(int $seconds, ?int $connect = null): static;

    /**
     * A copy of this client that sends every call with one HTTP method, for
     * proxies or WAF rules that expect it. Calls carrying a secret are still
     * sent as POST, so a forced GET never puts one in a URL. Retries and
     * caching still follow whether the function is read-only, not the method.
     */
    public function withHttpMethod(HttpMethod $method): static;

    /**
     * Dispatch one of the package's events (AccountCreated, ...) through Laravel.
     */
    public function dispatch(object $event): void;

    public function accounts(): Accounts;

    public function suspensions(): Suspensions;

    public function packages(): Packages;

    public function quotas(): Quotas;

    public function sessions(): Sessions;

    public function server(): Server;

    public function dns(): Dns;

    public function domains(): Domains;

    public function usage(): Usage;

    public function backups(): Backups;

    public function resellers(): Resellers;

    public function ssl(): Ssl;

    public function tokens(): Tokens;

    public function transfers(): Transfers;

    public function featureLists(): FeatureLists;

    /**
     * Every documented WHM API 1 function as a typed method, grouped like cPanel's docs.
     */
    public function api(): WhmApi;

    /**
     * Several WHM API 1 functions in one request, through WHM's batch function:
     * Whm::batch()->add('version')->add('accountsummary', ['user' => 'acme'])->send().
     */
    public function batch(): WhmBatch;

    /**
     * Run cPanel UAPI functions as this account, through WHM's uapi_cpanel.
     */
    public function asUser(string $user): CpanelUser;

    public function config(): ConnectionConfig;
}
