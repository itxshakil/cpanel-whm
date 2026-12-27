<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Itxshakil\CpanelWhm\Contracts\Transport;
use Itxshakil\CpanelWhm\Contracts\WhmClient as WhmClientContract;
use Itxshakil\CpanelWhm\Doctor\ConnectionDoctor;
use Itxshakil\CpanelWhm\Doctor\ConnectionReport;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Modules\CpanelUser;
use Itxshakil\CpanelWhm\Support\ConnectionConfig;
use Itxshakil\CpanelWhm\Testing\WhmFake;
use Itxshakil\CpanelWhm\Transport\HttpTransport;
use SensitiveParameter;

/**
 * Resolves named connections, like DatabaseManager. Calls it does not know
 * are forwarded to the default connection, so Whm::accounts() works.
 *
 * @mixin WhmClient
 */
class WhmManager
{
    /**
     * @var array<string, WhmClient>
     */
    private array $clients = [];

    private ?WhmFake $fake = null;

    public function __construct(private Container $container) {}

    /**
     * Point the manager at a new application and forget resolved clients.
     * Octane calls this with each request's sandbox, so config and event
     * listeners changed during a request are seen. A fake is kept.
     */
    public function setContainer(Container $container): void
    {
        $this->container = $container;
        $this->clients = [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->connection()->{$method}(...$arguments);
    }

    /**
     * @throws InvalidConfiguration
     */
    public function connection(?string $name = null): WhmClientContract
    {
        $name ??= $this->getDefaultConnection();

        return $this->clients[$name] ??= $this->makeClient($this->configFor($name));
    }

    /**
     * The account a cPanel connection ('api' => 'cpanel') belongs to, for people
     * who have a cPanel API token but no WHM access:
     *
     *     Whm::cpanel('acme')->email()->list();
     *
     * @throws InvalidConfiguration when the connection is a WHM connection
     */
    public function cpanel(?string $connection = null): CpanelUser
    {
        $client = $this->connection($connection);
        $config = $client->config();

        // The placeholder host Whm::fake() uses without any WHM settings stands in for either kind.
        if (! $config->isCpanel() && ! ($this->fake instanceof WhmFake && $config->host === 'whm.test')) {
            throw InvalidConfiguration::notCpanel($config->name);
        }

        return $client->asUser($config->user);
    }

    /**
     * A client for a server that isn't in config/cpanel-whm.php, such as one
     * read from a servers table:
     *
     *     Whm::build(['host' => $server->host, 'token' => decrypt($server->token)], name: "server-{$server->id}");
     *
     * The array takes the same keys as a configured connection and is validated
     * the same way. The client gets the same events, cache and retries, and
     * Whm::fake() covers it. It isn't remembered: build it again when needed,
     * or keep it. $name shows up in events, logs and cache keys.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws InvalidConfiguration
     */
    public function build(#[SensitiveParameter] array $config, string $name = 'runtime'): WhmClientContract
    {
        // Null is "not set", as env() gives for a missing variable.
        $config['read_only'] ??= $this->sharedSettings()['read_only'];

        try {
            $connection = ConnectionConfig::fromArray($name, $config);
        } catch (InvalidConfiguration $invalidConfiguration) {
            if (! $this->fake instanceof WhmFake) {
                throw $invalidConfiguration;
            }

            $connection = ConnectionConfig::fake($name, $config);
        }

        return $this->makeClient($connection);
    }

    /**
     * @throws InvalidConfiguration
     */
    public function configFor(string $name): ConnectionConfig
    {
        $config = $this->config()->get("cpanel-whm.connections.{$name}");

        // Under the fake, a test app with no WHM settings still works. Anything
        // production would reject (a typo in the name, a cPanel port) still
        // throws, so the test fails where the app would.
        if (! is_array($config)) {
            $connections = $this->config()->get('cpanel-whm.connections');

            if ($this->fake instanceof WhmFake && (! is_array($connections) || $connections === [])) {
                return ConnectionConfig::fake($name, $this->sharedSettings());
            }

            throw InvalidConfiguration::unknownConnection($name);
        }

        /** @var array<string, mixed> $config */
        // Null is "not set", as env() gives for a missing variable.
        $config['read_only'] ??= $this->sharedSettings()['read_only'];

        try {
            return ConnectionConfig::fromArray($name, $config);
        } catch (InvalidConfiguration $invalidConfiguration) {
            if ($this->fake instanceof WhmFake && self::isUnset($config)) {
                return ConnectionConfig::fake($name, $config);
            }

            throw $invalidConfiguration;
        }
    }

    /**
     * A connection whose host or token is empty, as in an app (or CI) without
     * the WHM_* variables.
     *
     * @param  array<string, mixed>  $config
     */
    private static function isUnset(array $config): bool
    {
        foreach (['host', 'token'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                return true;
            }
        }

        return false;
    }

    public function getDefaultConnection(): string
    {
        $default = $this->config()->get('cpanel-whm.default');

        return is_string($default) && $default !== '' ? $default : 'main';
    }

    /**
     * @return list<string>
     */
    public function connectionNames(): array
    {
        $connections = $this->config()->get('cpanel-whm.connections');

        return is_array($connections) ? array_map(strval(...), array_keys($connections)) : [];
    }

    /**
     * Run the whm:doctor checks against a connection and return the report.
     */
    public function ping(?string $connection = null): ConnectionReport
    {
        return $this->container->make(ConnectionDoctor::class)->diagnose($this, $connection ?? $this->getDefaultConnection());
    }

    /**
     * Replace every connection's transport with a fake. Pass responses keyed by
     * function name; see the testing docs.
     *
     * @param  array<string, mixed>  $responses
     */
    public function fake(array $responses = []): WhmFake
    {
        $this->fake = new WhmFake($responses);
        $this->clients = [];

        return $this->fake;
    }

    public function isFaked(): bool
    {
        return $this->fake instanceof WhmFake;
    }

    public function getFake(): ?WhmFake
    {
        return $this->fake;
    }

    /**
     * Forget resolved clients, e.g. after config changes at runtime.
     */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->clients = [];

            return;
        }

        unset($this->clients[$name]);
    }

    /**
     * What a connection gets when it doesn't set its own.
     *
     * @return array<string, mixed>
     */
    private function sharedSettings(): array
    {
        return ['read_only' => $this->config()->get('cpanel-whm.read_only', false)];
    }

    private function cacheSetting(string $key): ?string
    {
        $value = $this->config()->get("cpanel-whm.cache.{$key}");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function makeClient(ConnectionConfig $config): WhmClient
    {
        return new WhmClient(
            $this->fake instanceof WhmFake ? $config->withoutRetryDelay() : $config,
            $this->transport(),
            $this->container->make(Dispatcher::class),
            $this->container->bound(CacheFactory::class) ? $this->container->make(CacheFactory::class) : null,
            cacheStore: $this->cacheSetting('store'),
            cachePrefix: $this->cacheSetting('prefix') ?? 'cpanel-whm',
        );
    }

    private function transport(): Transport
    {
        return $this->fake ?? $this->container->make(HttpTransport::class);
    }

    private function config(): Repository
    {
        return $this->container->make(Repository::class);
    }
}
