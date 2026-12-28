<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Support;

use Itxshakil\CpanelWhm\Data\CreatedAccount;
use Itxshakil\CpanelWhm\Data\CreatedEmailAccount;
use Itxshakil\CpanelWhm\Data\CreatedFtpAccount;
use Itxshakil\CpanelWhm\Data\CreatedMysqlUser;
use Itxshakil\CpanelWhm\Data\CreatedToken;
use Itxshakil\CpanelWhm\Data\LoginSession;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Data\RemoteServer;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Exceptions\WhmCommandFailed;
use Itxshakil\CpanelWhm\Transport\CpanelTransport;
use Itxshakil\CpanelWhm\WhmClient;
use Itxshakil\CpanelWhm\WhmRequest;
use Itxshakil\CpanelWhm\WhmResponse;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;

/**
 * dump() and dd() show an object's real properties next to __debugInfo(), so
 * they would print the token these classes hide from var_dump(). This makes them
 * show __debugInfo() alone.
 *
 * @internal
 */
final class DumpCasters
{
    private const array CLASSES = [
        ConnectionConfig::class,
        CpanelTransport::class,
        CreatedAccount::class,
        CreatedEmailAccount::class,
        CreatedFtpAccount::class,
        CreatedMysqlUser::class,
        CreatedToken::class,
        LoginSession::class,
        NewAccount::class,
        RemoteServer::class,
        UapiResult::class,
        Upload::class,
        WhmClient::class,
        WhmRequest::class,
        WhmResponse::class,
    ];

    public static function register(): void
    {
        // Part of Laravel; a plain PHP project may not have it.
        if (! class_exists(AbstractCloner::class)) {
            return;
        }

        foreach (self::CLASSES as $class) {
            AbstractCloner::$defaultCasters[$class] ??= static fn (object $object): array => method_exists($object, '__debugInfo') ? (array) $object->__debugInfo() : [];
        }

        // An exception keeps its message, file and trace. Only WHM's own words
        // are masked here; the response inside it has its own caster.
        AbstractCloner::$defaultCasters[WhmCommandFailed::class] ??= static function (WhmCommandFailed $exception, array $properties): array {
            $reason = "\0".WhmCommandFailed::class."\0reason";

            if (is_string($properties[$reason] ?? null)) {
                $properties[$reason] = Redactor::redactString($properties[$reason]);
            }

            return $properties;
        };
    }
}
