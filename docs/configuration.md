# Configuration

Publish the config with `php artisan vendor:publish --tag=cpanel-whm-config` (or let `whm:install` do it).

## Connections

```php
'default' => env('WHM_CONNECTION', 'main'),

'connections' => [
    'main' => [
        'host' => env('WHM_HOST'),
        'user' => env('WHM_USER', 'root'),
        'token' => env('WHM_TOKEN'),
        'verify_tls' => (bool) env('WHM_VERIFY_TLS', true),
        'ca_bundle' => env('WHM_CA_BUNDLE'),
        'pinned_public_key' => env('WHM_PINNED_PUBLIC_KEY'),
        'timeout' => (int) env('WHM_TIMEOUT', 30),
        'connect_timeout' => (int) env('WHM_CONNECT_TIMEOUT', 10),
        'timezone' => env('WHM_TIMEZONE'),
    ],
],
```

| Key | Notes |
| --- | --- |
| `host` | `server.example.com` (https and port 2087 are assumed), or a full URL such as `https://203.0.113.5:2087`. Ports 2082, 2083, 2095 and 2096 serve cPanel and Webmail and are rejected: WHM API 1 does not answer there. |
| `user` | The user the token belongs to: `root` or a reseller. |
| `token` | A WHM API token. Passwords and the access hash (deprecated in cPanel & WHM 64) are not supported. |
| `api` | `whm` (default) or `cpanel`. A `cpanel` connection holds one account's own token: `user` is then required, the port defaults to 2083, and only `Whm::cpanel()` works on it. |
| `read_only` | Set it here to override the top-level `read_only` (`WHM_READ_ONLY`) for one connection. `true` refuses every call that would change something, with `ReadOnlyConnection`, before it is sent. That includes UAPI calls, batches, login links and functions the package doesn't know. All of cPanel API 2 (cron jobs, unpacking) counts as a change. |
| `verify_tls` | Keep `true`. Set `false` only for a server reached by IP with a self-signed certificate, and pin its key (below); `whm:doctor` warns when nothing is pinned. |
| `ca_bundle` | Path to a PEM file with the CA that signed WHM's certificate, or the self-signed certificate itself. The certificate is then verified against it instead of the system's CAs. The name must still match, so use it when you connect by hostname. |
| `pinned_public_key` | `sha256//<base64>` of the certificate's public key; several separated by `;`. Calls fail unless the server's key matches, even with `verify_tls` off, which keeps a self-signed certificate reached by IP safe from interception. `whm:doctor` prints the server's pin. Needs the curl extension. |
| `timeout` | Seconds per call. Without an explicit timeout, `createacct` gets at least 120 seconds (it sets up DNS, mail and DKIM) and `terminatereseller` at least 600, through the modules, `Whm::call()`, `Whm::api()` and `whm:call` alike. For a caller that must answer quickly, such as a status page, use a short-timeout copy: `Whm::timeout(5, connect: 2)->server()->version()`. |
| `connect_timeout` | Seconds to open the connection. |
| `allow_insecure_http` | Optional, default `false`. A plain `http://` host sends the token unencrypted, so `whm:doctor` fails it. Set `true` only when the network between the app and WHM is private; the doctor then warns instead. |
| `timezone` | Optional. The server's timezone identifier, such as `America/Toronto` (`timedatectl show -p Timezone --value` prints it). Backup dates are calendar days on the server, so a date object passed to `backups()->restore()` or `backups()->users()` is converted to this timezone before the day is taken. Without it, the object's own timezone is used. Date strings are always taken as written. |

Add more servers as more entries and pick one with `Whm::connection('name')` or `--connection=name`.

### Servers stored elsewhere

When servers live in a database table rather than in config, build a client from the same keys:

```php
$client = Whm::build([
    'host' => $server->host,
    'user' => $server->whm_user,
    'token' => decrypt($server->whm_token),
], name: "server-{$server->id}");

$client->accounts()->list();
```

The array is validated like a configured connection, and the client gets the same events, cache, retries and `Whm::fake()` support. `name` shows up in events, logs and cache keys, so give each server its own. Built clients aren't remembered; build one when you need it, or keep it for the request.

## Creating the token

In WHM: **Development › Manage API Tokens › Generate Token**. Give it only the privileges your app needs, and set an expiry. Copy it immediately: WHM will not show it again. Expired tokens are not deleted automatically.

## Retries

```php
'connections' => [
    'main' => [
        // ...
        'retry' => [
            'times' => (int) env('WHM_RETRY_TIMES', 2),
            'sleep_ms' => (int) env('WHM_RETRY_SLEEP_MS', 250),
        ],
    ],
],
```

Retries are on by default (two more attempts). Only read-only functions are retried, and only after a connection error or an HTTP 5xx. The wait grows with each attempt (250 ms, then 500 ms), so a read against a server that's down can take up to three times the timeout. Set `times` to `0` to turn retries off for the connection, or use `Whm::withoutRetries()` for one call site. If your queued jobs already retry, `0` avoids retrying at two levels.

## Cache

```php
'cache' => [
    'store' => env('WHM_CACHE_STORE'),   // null: the default cache store
    'prefix' => 'cpanel-whm',
],
```

Used by `Whm::cache($ttl)`. Keys include the connection, the function and its parameters.

## Logging

```php
'log_channel' => env('WHM_LOG_CHANNEL'),
'log_responses' => (bool) env('WHM_LOG_RESPONSES', false),
'log_levels' => ['success' => 'info', 'command_failed' => 'warning', 'error' => 'warning'],
```

When `log_channel` is set, every call is logged to that channel with the function, connection, duration and redacted parameters. The level depends on the outcome: `success`, `command_failed` (WHM or UAPI answered and said no) or `error` (an HTTP or connection error). Change them in `log_levels`, e.g. `debug` for successes and `error` for errors.

With `WHM_LOG_RESPONSES=true` each entry also carries WHM's answer (the reason, warnings, data, or UAPI's errors), redacted the same way as the parameters. It's off by default because answers can be large and hold customer data.

## whm:doctor requirements

```php
'doctor' => [
    'required_privileges' => ['create-acct', 'suspend-acct', 'kill-acct'],
    'required_functions' => ['createacct', 'uapi_cpanel'],
    'minimum_version' => '11.110',
],
```

`whm:doctor` fails when the token lacks a listed privilege (from `myprivs`) or the server lacks a listed function (from `applist`), and warns when the server is older than `minimum_version`.
