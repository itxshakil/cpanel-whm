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
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Transport\CpanelTransport;
use Itxshakil\CpanelWhm\WhmClient;
use Itxshakil\CpanelWhm\WhmRequest;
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
        Upload::class,
        WhmClient::class,
        WhmRequest::class,
    ];

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        // Part of Laravel; a plain PHP project may not have it.
        if (! class_exists(AbstractCloner::class)) {
            return;
        }

        foreach (self::CLASSES as $class) {
            if (method_exists($class, '__debugInfo')) {
                AbstractCloner::$defaultCasters[$class] ??= static fn (object $object): array => method_exists($object, '__debugInfo') ? (array) $object->__debugInfo() : [];
            }
        }
    }
}
