<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Support;

use Itxshakil\CpanelWhm\Data\Value;

/**
 * Whether a call changes something on the server, which decides when
 * WhmFunctionSucceeded fires.
 *
 * uapi_cpanel and cpanel (with apiversion 3) run a UAPI function inside, so
 * the answer comes from that function's catalog entry: Email::list_pops is a
 * read, Email::add_pop a change. A function the catalog doesn't know counts
 * as a change, as FunctionCatalog::isReadOnly() treats it.
 *
 * @internal
 */
final class Changes
{
    /**
     * Reads that cPanel's documentation marks as changes, or doesn't mark at all.
     * Only functions that plainly return something are listed. They are still
     * never cached or retried.
     *
     * @var list<string>
     */
    private const array READS = [
        'backup_date_list',
        'backup_user_list',
        'fetch_ssl_vhosts',
        'WebApp::fetch_logs',
        'WebApp::get_available',
        'WebApp::has_feature',
        'WebApp::list',
        'WebsiteBackup::list_backups',
        'WebsiteBackup::list_operations',
        'WebsiteBackup::operation_status',
    ];

    /**
     * cPanel API 2 has no such documentation, so every other function of it counts as a change.
     *
     * @var list<string>
     */
    private const array API_2_READS = ['Cron::listcron'];

    /**
     * @param  array<string, mixed>  $params  the normalised parameters of the call
     */
    public static function made(string $function, array $params): bool
    {
        if ($function === 'batch') {
            return self::batchChanges($params);
        }

        $uapi = self::uapiFunction($function, $params);

        if ($uapi !== null) {
            return ! (FunctionCatalog::uapi($uapi[0], $uapi[1])['readOnly'] ?? false) && ! in_array("{$uapi[0]}::{$uapi[1]}", self::READS, true);
        }

        if ($function === 'cpanel' && Value::string($params['cpanel_jsonapi_apiversion'] ?? null) === '2') {
            return ! in_array(Value::string($params['cpanel_jsonapi_module'] ?? null).'::'.Value::string($params['cpanel_jsonapi_func'] ?? null), self::API_2_READS, true);
        }

        return ! FunctionCatalog::isReadOnly($function) && ! in_array($function, self::READS, true);
    }

    /**
     * Whether any command of a batch changes something. A command that can't be
     * read with certainty (a repeated parameter, no command at all) counts as one.
     *
     * @param  array<string, mixed>  $params
     */
    private static function batchChanges(array $params): bool
    {
        $commands = 0;

        foreach ($params as $key => $value) {
            $key = (string) $key;

            if (in_array($key, ['abort_on_error', 'api.version'], true)) {
                continue;
            }

            // WHM might still read a key this package doesn't know as a command.
            if (preg_match('/^command(?:-\d+)?$/D', $key) !== 1) {
                return true;
            }

            $commands++;

            if (! is_string($value)) {
                return true;
            }

            [$function, $query] = array_pad(explode('?', $value, 2), 2, '');
            $inner = [];

            foreach (array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== '') as $pair) {
                [$name, $argument] = array_map(urldecode(...), array_pad(explode('=', $pair, 2), 2, ''));

                if (isset($inner[$name])) {
                    return true;
                }

                $inner[$name] = $argument;
            }

            if ($function === 'batch' || self::made($function, $inner)) {
                return true;
            }
        }

        return $commands === 0;
    }

    /**
     * The UAPI module and function a uapi_cpanel or cpanel call runs, or null.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: string}|null
     */
    public static function uapiFunction(string $function, array $params): ?array
    {
        [$moduleKey, $functionKey] = match (true) {
            $function === 'uapi_cpanel' => ['cpanel.module', 'cpanel.function'],
            $function === 'cpanel' && Value::string($params['cpanel_jsonapi_apiversion'] ?? null) === '3' => ['cpanel_jsonapi_module', 'cpanel_jsonapi_func'],
            default => [null, null],
        };

        if ($moduleKey === null || $functionKey === null) {
            return null;
        }

        $module = Value::string($params[$moduleKey] ?? null);
        $name = Value::string($params[$functionKey] ?? null);

        return $module !== null && $name !== null ? [$module, $name] : null;
    }
}
