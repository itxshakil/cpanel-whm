<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Facades;

use Illuminate\Support\Facades\Facade;
use Itxshakil\CpanelWhm\Testing\FakeConnectionFailure;
use Itxshakil\CpanelWhm\Testing\FakeSequence;
use Itxshakil\CpanelWhm\Testing\WhmFake;
use Itxshakil\CpanelWhm\Transport\TransportResponse;
use Itxshakil\CpanelWhm\WhmManager;

/**
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient connection(?string $name = null)
 * @method static \Itxshakil\CpanelWhm\Modules\CpanelUser cpanel(?string $connection = null)
 * @method static \Itxshakil\CpanelWhm\WhmResponse callJson(string $function, array<string, mixed> $body = [], ?int $timeout = null)
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient signedInAs(string $user)
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient build(array<string, mixed> $config, string $name = 'runtime')
 * @method static \Itxshakil\CpanelWhm\WhmResponse call(string $function, array<string, mixed> $params = [], ?\Itxshakil\CpanelWhm\Enums\HttpMethod $method = null, ?int $timeout = null)
 * @method static \Itxshakil\CpanelWhm\WhmBatch batch()
 * @method static \Itxshakil\CpanelWhm\Modules\Accounts accounts()
 * @method static \Itxshakil\CpanelWhm\Modules\Suspensions suspensions()
 * @method static \Itxshakil\CpanelWhm\Modules\Packages packages()
 * @method static \Itxshakil\CpanelWhm\Modules\Quotas quotas()
 * @method static \Itxshakil\CpanelWhm\Modules\Sessions sessions()
 * @method static \Itxshakil\CpanelWhm\Modules\Server server()
 * @method static \Itxshakil\CpanelWhm\Modules\Dns dns()
 * @method static \Itxshakil\CpanelWhm\Modules\Domains domains()
 * @method static \Itxshakil\CpanelWhm\Modules\Usage usage()
 * @method static \Itxshakil\CpanelWhm\Modules\Backups backups()
 * @method static \Itxshakil\CpanelWhm\Modules\Resellers resellers()
 * @method static \Itxshakil\CpanelWhm\Modules\Ssl ssl()
 * @method static \Itxshakil\CpanelWhm\Modules\Tokens tokens()
 * @method static \Itxshakil\CpanelWhm\Modules\Transfers transfers()
 * @method static \Itxshakil\CpanelWhm\Modules\FeatureLists featureLists()
 * @method static \Itxshakil\CpanelWhm\Api\WhmApi api()
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient cache(int|\DateInterval|\DateTimeInterface $ttl, ?string $store = null)
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient withoutCache()
 * @method static void flushCache()
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient withoutRetries()
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient withHttpMethod(\Itxshakil\CpanelWhm\Enums\HttpMethod $method)
 * @method static \Itxshakil\CpanelWhm\Contracts\WhmClient timeout(int $seconds, ?int $connect = null)
 * @method static \Itxshakil\CpanelWhm\Modules\CpanelUser asUser(string $user)
 * @method static \Itxshakil\CpanelWhm\Support\ConnectionConfig config()
 * @method static \Itxshakil\CpanelWhm\Support\ConnectionConfig configFor(string $name)
 * @method static \Itxshakil\CpanelWhm\Doctor\ConnectionReport ping(?string $connection = null)
 * @method static string getDefaultConnection()
 * @method static list<string> connectionNames()
 * @method static bool isFaked()
 * @method static \Itxshakil\CpanelWhm\Testing\WhmFake|null getFake()
 * @method static void dispatch(object $event)
 * @method static void purge(?string $name = null)
 *
 * @see WhmManager
 */
final class Whm extends Facade
{
    /**
     * Fake every WHM call. Responses are keyed by function name ("*" for any).
     *
     * @param  array<string, mixed>  $responses
     */
    public static function fake(array $responses = []): WhmFake
    {
        /** @var WhmManager $manager */
        $manager = self::getFacadeRoot();

        return $manager->fake($responses);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    public static function response(array $data = [], string $reason = 'OK', array $metadata = []): TransportResponse
    {
        return WhmFake::response($data, $reason, $metadata);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function failure(string $reason, array $data = []): TransportResponse
    {
        return WhmFake::failure($reason, $data);
    }

    /**
     * WHM's answer when the named cPanel account doesn't exist; the client
     * throws AccountNotFound for it.
     */
    public static function accountNotFound(string $user = 'acme'): TransportResponse
    {
        return WhmFake::accountNotFound($user);
    }

    public static function httpError(int $status = 500, string $body = ''): TransportResponse
    {
        return WhmFake::httpError($status, $body);
    }

    public static function connectionError(string $message = 'Connection refused'): FakeConnectionFailure
    {
        return WhmFake::connectionError($message);
    }

    /**
     * A read timeout after the call was sent: mayHaveReachedServer() is true.
     */
    public static function timedOutAfterSending(int $seconds = 30): FakeConnectionFailure
    {
        return WhmFake::timedOutAfterSending($seconds);
    }

    /**
     * @param  list<string>  $warnings
     * @param  list<string>  $messages
     */
    public static function uapi(mixed $data = [], array $warnings = [], array $messages = []): TransportResponse
    {
        return WhmFake::uapi($data, $warnings, $messages);
    }

    /**
     * @param  string|list<string>  $errors
     */
    public static function uapiFailure(string|array $errors): TransportResponse
    {
        return WhmFake::uapiFailure($errors);
    }

    public static function sequence(mixed ...$responses): FakeSequence
    {
        return WhmFake::sequence(...$responses);
    }

    /**
     * A response saved with php artisan whm:record.
     */
    public static function fixture(string $path): TransportResponse
    {
        return WhmFake::fixture($path);
    }

    protected static function getFacadeAccessor(): string
    {
        return WhmManager::class;
    }
}
