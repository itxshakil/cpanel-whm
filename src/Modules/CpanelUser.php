<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Api\UapiApi;
use Itxshakil\CpanelWhm\Contracts\WhmClient;
use Itxshakil\CpanelWhm\Data\ResourceUsage;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Support\UsernameRules;
use Itxshakil\CpanelWhm\WhmResponse;
use SensitiveParameter;

/**
 * Runs cPanel UAPI functions as one account through WHM's uapi_cpanel, using
 * the WHM token. No per-account cPanel credentials are needed.
 *
 *     Whm::asUser('acme')->uapi('Email', 'list_pops');
 */
class CpanelUser extends Module
{
    private readonly string $user;

    /**
     * @internal Use Whm::asUser().
     */
    public function __construct(WhmClient $client, string $user, private readonly bool $signedIn = false)
    {
        parent::__construct($client);

        $this->user = UsernameRules::normalise($user);
    }

    /**
     * Every documented UAPI function as a typed method, by module:
     * Whm::asUser('acme')->api()->email()->listPops().
     */
    public function api(): UapiApi
    {
        return new UapiApi($this);
    }

    /**
     * Mailboxes and forwarders, with typed results.
     */
    public function email(): UserEmail
    {
        return new UserEmail($this);
    }

    /**
     * MySQL databases, users and grants, with typed results.
     */
    public function mysql(): UserMysql
    {
        return new UserMysql($this);
    }

    /**
     * Subdomains: list, add and delete, with typed results.
     */
    public function subdomains(): UserSubdomains
    {
        return new UserSubdomains($this);
    }

    /**
     * The account's backups, and a full backup into its home directory or over SCP.
     */
    public function backups(): UserBackups
    {
        return new UserBackups($this);
    }

    /**
     * Files and folders: list, read, write, upload, unpack and trash.
     */
    public function files(): UserFiles
    {
        return new UserFiles($this);
    }

    /**
     * Aliases and addon domains, with typed results.
     */
    public function domains(): UserDomains
    {
        return new UserDomains($this);
    }

    /**
     * cPanel's Web Apps: stage, configure, deploy and read logs.
     */
    public function webApps(): UserWebApps
    {
        return new UserWebApps($this);
    }

    /**
     * Cron jobs: list, add, update and remove.
     */
    public function cron(): UserCron
    {
        return new UserCron($this);
    }

    /**
     * FTP accounts: list, create, change and delete.
     */
    public function ftp(): UserFtp
    {
        return new UserFtp($this);
    }

    /**
     * What the account uses of its limits: disk, databases, mailboxes and, on
     * CloudLinux, CPU and memory. The ids differ between servers.
     *
     * @return Collection<int, ResourceUsage>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function resourceUsage(): Collection
    {
        return collect($this->rows($this->api()->resourceUsage()->getUsages()->data))->map(ResourceUsage::fromArray(...))->values();
    }

    public function user(): string
    {
        return $this->user;
    }

    /**
     * The same account, signed in to cPanel itself instead of going through WHM.
     * A few functions only work this way: file uploads, JSON bodies, and starting
     * the first web app of an account. The methods that need it use it on their
     * own; keep the returned object to reuse one login for several calls.
     *
     * Signing in creates a cPanel session, so a read-only connection refuses it.
     */
    public function session(): self
    {
        $client = $this->client->signedInAs($this->user);

        return $client === $this->client || $this->signedIn ? $this : new self($client, $this->user, true);
    }

    /**
     * The server's timezone from the connection's settings.
     *
     * @internal
     */
    public function timezone(): ?string
    {
        return $this->client->config()->timezone;
    }

    /**
     * Run a UAPI function. With an Upload among the parameters it goes through
     * session(), since WHM can't pass a file on.
     *
     * @param  array<string, mixed>  $params
     * @param  int|null  $timeout  seconds, when the function needs longer than the connection's timeout
     *
     * @throws InvalidArgumentException when $params tries to set cpanel.user, cpanel.module or cpanel.function
     * @throws UapiCallFailed when the UAPI function reports failure
     * @throws WhmException
     */
    public function uapi(string $module, string $function, #[SensitiveParameter] array $params = [], ?int $timeout = null): UapiResult
    {
        $hasFile = array_filter($params, static fn (mixed $value): bool => $value instanceof Upload) !== [];
        $client = $hasFile ? $this->session()->client : $this->client;

        // POST keeps whatever the function receives (passwords included) out of URLs.
        return $this->result($module, $function, $client->call('uapi_cpanel', $this->parameters($module, $function, $params), HttpMethod::Post, $timeout));
    }

    /**
     * Run a UAPI function that takes a JSON body, such as
     * Personalization::set. It always goes through session().
     *
     * @param  array<string, mixed>  $body
     *
     * @throws InvalidArgumentException when $body tries to set cpanel.user, cpanel.module or cpanel.function
     * @throws UapiCallFailed when the UAPI function reports failure
     * @throws WhmException
     */
    public function uapiJson(string $module, string $function, #[SensitiveParameter] array $body = [], ?int $timeout = null): UapiResult
    {
        return $this->result($module, $function, $this->session()->client->callJson('uapi_cpanel', $this->parameters($module, $function, $body), $timeout));
    }

    /**
     * Run a cPanel API 2 function; its rows are in $result->data. cPanel has
     * deprecated API 2; use it only for what UAPI doesn't have, such as cron jobs.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws InvalidArgumentException when $params tries to set a cpanel_jsonapi_* parameter
     * @throws UapiCallFailed when the function reports failure
     * @throws WhmException
     */
    public function api2(string $module, string $function, #[SensitiveParameter] array $params = [], ?int $timeout = null): UapiResult
    {
        self::refuseReserved($params, 'cpanel_jsonapi_', 'api2()');

        $response = $this->client->call('cpanel', [
            'cpanel_jsonapi_user' => $this->user,
            'cpanel_jsonapi_apiversion' => 2,
            'cpanel_jsonapi_module' => $module,
            'cpanel_jsonapi_func' => $function,
            ...$params,
        ], HttpMethod::Post, $timeout);

        return new UapiResult(true, $this->rows($response->get('cpanelresult.data')));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function parameters(string $module, string $function, #[SensitiveParameter] array $params): array
    {
        self::refuseReserved($params, 'cpanel.', 'uapi()');

        return ['cpanel.user' => $this->user, 'cpanel.module' => $module, 'cpanel.function' => $function, ...$params];
    }

    /**
     * Params often carry user input (the generated API's $extra passes it on as is),
     * and a key that names the account would run the function as another one.
     *
     * @param  array<string, mixed>  $params
     */
    private static function refuseReserved(#[SensitiveParameter] array $params, string $prefix, string $method): void
    {
        foreach (array_keys($params) as $key) {
            if (str_starts_with(mb_strtolower(trim((string) $key)), $prefix)) {
                throw new InvalidArgumentException("UAPI parameter [{$key}] is reserved: the account, module and function are set by asUser() and {$method}.");
            }
        }
    }

    private function result(string $module, string $function, WhmResponse $response): UapiResult
    {
        $uapi = $response->get('uapi');
        $result = UapiResult::fromArray(is_array($uapi) ? $uapi : []);

        // The client throws when data.uapi reports failure; this catches an answer without data.uapi.
        if (! $result->successful) {
            throw new UapiCallFailed($module, $function, $result);
        }

        return $result;
    }
}
