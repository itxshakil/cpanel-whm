# Accounts, suspensions, packages and sessions

All examples use the facade, `Itxshakil\CpanelWhm\Facades\Whm`. Classes you pass in (`NewAccount`, `DnsRecord`, `Upload`, ...) are in `Itxshakil\CpanelWhm\Data`, `Filter` is in `Support`, `SearchType` and `SessionService` are in `Enums`, and events are in `Events`. The same methods exist on an injected `Itxshakil\CpanelWhm\Contracts\WhmClient` and on `Whm::connection('name')`.

## What methods return

Every module follows the same rule:

- Reads return typed objects or collections (`Account`, `Collection<Package>`, `DnsZone`, ...).
- Creates return a typed object for what was created: `CreatedAccount`, `CreatedToken`, `LoginSession`, `InstalledCertificate`.
- Changes that produce a value you need return that value: the new zone serial from DNS edits, the name WHM saved a package under, the pkgacct session id, the AutoSSL process id.
- Most other changes return WHM's `WhmResponse`, so you can read `warnings()`: WHM can report success while refusing part of a request.

A failed call always throws a `WhmException`, and arguments that can't be right (an empty path, a malformed cron schedule) throw an `InvalidArgumentException` before anything is sent. No method signals failure through its return value.

## Accounts

| Method | WHM function | Returns |
| --- | --- | --- |
| `create(NewAccount $account, ?int $timeout = null)` | `createacct` (POST; at least 120 s unless you pass `$timeout`, e.g. below your queue's `retry_after`) | `CreatedAccount` |
| `createOrRecover(NewAccount $account, ?int $timeout = null)` | `createacct`; after a timeout that may have reached WHM, an HTTP 5xx or an unreadable answer, `accountsummary` | `CreatedAccount` (`recovered` is true when it was found afterwards). An account that existed before the call is never returned |
| `list(?Filter $filter = null)` | `listaccts` | `Collection<Account>` |
| `search(string $term, SearchType $by = User, bool $exact = false)` | `listaccts` | `Collection<Account>` |
| `find(string $user)` | `accountsummary` | `?Account` (null when it does not exist) |
| `exists(string $user)` | `accountsummary` | `bool` |
| `isUsernameAvailable(string $username)` | local rules, then `verify_new_username` | `bool` |
| `suggestUsername(string $from, ?Closure $isTaken = null)` | local rules, then `verify_new_username` | `string`: a free name made from an email address or domain |
| `changePassword(string $user, string $password, bool $syncDatabasePasswords = false)` | `passwd` (POST) | `WhmResponse` |
| `changePackage(string $user, string $package)` | `changepackage` | `WhmResponse` |
| `modify(string $user, array $changes)` | `modifyacct` (POST) | `WhmResponse` |
| `changePrimaryDomain(string $user, string $domain)` | `modifyacct` with `DNS` (POST) | `WhmResponse` |
| `rename(string $user, string $newUsername)` | `modifyacct` with `newuser` (POST); the new name is checked first | `WhmResponse` |
| `changeIp(string $user, string $ip)` | `setsiteip` (POST) | `WhmResponse` |
| `remove(string $user, bool $keepDns = false)` | `removeacct` (POST) | `WhmResponse` |
| `removeIfExists(string $user, bool $keepDns = false)` | `removeacct` (POST); a missing account counts as done | `bool`: true when this call removed it |

### Creating

```php
$created = Whm::accounts()->create(new NewAccount(
    username: 'acme',
    domain: 'acme.example',
    package: 'starter',
    password: null,                  // a strong one is generated
    contactEmail: 'ops@acme.example',
    dedicatedIp: false,
    owner: 'reseller1',
    extra: ['spf' => 1],             // any other createacct parameter
));
```

Typed overrides of the package's settings for this one account: `customIp` (a specific address), `quotaMb`, `bandwidthMb` (a number or `'unlimited'`), `featureList`, `owner`, `maxEmailsPerHour`, `language` and `shell`. Anything else goes in `extra`.

`CreatedAccount` has `username` (the one WHM assigned: it can differ from the one you asked for), `domain`, `ip`, `package`, `nameservers`, `rawOutput` (WHM's creation log), the full `response` and `password`. Store `username`, not your input.

Without a password (in `password:` or `extra`), a 24-character one with lowercase, uppercase, digits and symbols is generated, because WHM does not return a password it generates itself. `$created->password` is the password the account was created with, given or generated. It is masked when the object is dumped, but not in `json_encode()`: don't return the object from a controller. And the `AccountCreated` event's copy has none.

To send exactly what you give, with no local username rules, no domain lowercasing and no generated password, use `(new NewAccount(...))->asGiven()`. WHM then does its own validation, and without a password it generates one you won't get back (`$created->password` is null).

### Account

`Account` has `username`, `domain`, `package`, `ip`, `email` (null when WHM says `*unknown*`), `owner`, `suspended`, `suspendReason`, `diskUsed`, `diskLimit` (as WHM formats them, e.g. `120M`), `createdAt` and `raw` (everything WHM returned).

It also has `suspendedAt`, `locked` (only root can unsuspend), `ipv6`, `backupEnabled`, `shell`, `theme`, `partition`, `inodesUsed`, `inodesLimit`, and the limits `maxEmailsPerHour`, `maxEmailAccounts`, `maxDatabases`, `maxAddonDomains`, `maxSubdomains`, `maxAliases` and `maxFtpAccounts`. Limits are strings as WHM sends them: a number or `unlimited`.

### Filters

```php
Filter::where('domain', 'contains', 'acme')->andWhere('plan', '=', 'starter');
```

Operators: `contains`, `begins`, `eq` (`=`), `==`, `lt` (`<`), `lt_equal` (`<=`), `gt` (`>`), `gt_equal` (`>=`), `lt_handle_unlimited`, `gt_handle_unlimited`. Filters work on any list function: `Whm::call('listpkgs', Filter::where(...)->toParams())`.

## Suspensions

`suspend(string $user, string $reason = '', bool $lock = false)`, `unsuspend(string $user)` and `list()` (`Collection<SuspendedAccount>`). `lock: true` stops the account's reseller from unsuspending it.

For queue jobs that may be retried, `ensureSuspended()` and `ensureUnsuspended()` take the same arguments but read the account first and act only when its state differs. They return `true` when they changed something, and fire the event only then. A missing account still throws.

## Feature lists

```php
Whm::featureLists()->list();                                        // ['default', 'disabled', 'basic']
Whm::featureLists()->features('basic');                             // ['autossl' => true, 'changemx' => false, ...]
Whm::featureLists()->create('basic', ['autossl' => true]);          // features left out are off
Whm::featureLists()->update('basic', ['changemx' => true]);         // only the named features change
Whm::featureLists()->delete('basic');
```

Features are keyed by their id. `update()` refuses an empty list, because WHM would turn every feature off.

## Packages

`list()` returns `Collection<Package>` with `name`, `diskQuota`, `bandwidthLimit`, `featureList`, `maxAddonDomains`, `maxSubdomains`, `maxEmailAccounts`, `maxDatabases`, `maxFtpAccounts`, `dedicatedIp`, `maxAliases`, `maxMailingLists`, `maxEmailsPerHour`, `maxEmailQuota`, `theme`, `language`, `shell`, `cgi` and `raw`. Limits are strings as WHM sends them: a number or `unlimited`. `find(string $name)` returns one or null; with a reseller's token it also finds `res1_starter` from `find('starter')`, the name it was created with. `info(string $name)` reads one package's full settings with `getpkginfo`. `$package->toDefinition()` turns it back into a `PackageDefinition`, for example to copy it to another server.

```php
use Itxshakil\CpanelWhm\Data\PackageDefinition;

$name = Whm::packages()->create(new PackageDefinition(
    name: 'starter',
    diskQuotaMb: 10_240,
    bandwidthMb: PackageDefinition::UNLIMITED,
    maxEmailAccounts: 10,
    maxEmailsPerHour: 200,
    featureList: 'default',
    shell: false,
));                                                   // a reseller's package comes back as "reseller_starter"

Whm::packages()->update(new PackageDefinition($name, maxEmailAccounts: 25));   // only non-null settings are sent
Whm::packages()->delete($name);                                                // WHM refuses while an account uses it
Whm::packages()->deleteIfExists($name);                                        // false when it was already gone
```

Anything `PackageDefinition` doesn't name goes in `extra: ['digestauth' => 1]`.

## Quotas

`setDiskQuota(string $user, ?int $megabytes)` and `setBandwidthLimit(string $user, ?int $megabytes)`. `null` means unlimited.

## Sessions

```php
$session = Whm::sessions()->create('acme', SessionService::Cpanel, app: 'FileManager_Home', locale: 'fr');
```

Services: `Cpanel` (`cpaneld`), `Whm` (`whostmgrd`) and `Webmail` (`webmaild`, where the user is an email address). The URL works once; the session ends after 15 minutes without activity. Don't log it: `print_r($session)` masks it for you.

## Server

`version()`, `functions()` (from `applist`), `privileges()` and `hasPrivilege('create-acct')` (from `myprivs`; `all` means root), and `hostname()`.

```php
Whm::server()->loadAverage();                      // LoadAverage: one, five, fifteen
Whm::server()->services()->filter->isDown();       // ServiceStatus: enabled and reported not running (running is null when unmonitored)
Whm::server()->restartService('exim', queue: true);
Whm::server()->partitions();                       // DiskPartition: mount, totalBytes, usedBytes, percentUsed
Whm::server()->accountLimits();                    // AccountLimits: current, maximum (null = unlimited licence), remaining(), isFull()
```

## DNS

```php
use Itxshakil\CpanelWhm\Data\DnsRecord;

Whm::dns()->zones();                                   // Collection<string>
Whm::dns()->nameservers();                             // ['ns1.example.com', 'ns2.example.com'], the token user's defaults
$zone = Whm::dns()->zone('acme.example');              // DnsZone: domain, serial, records
$zone->first('www', 'A')?->value();                    // "203.0.113.10"
$zone->ofType('MX');
$zone->named('@');                                     // "@", "acme.example" and "acme.example." all match the apex

Whm::dns()->add('acme.example',
    DnsRecord::a('shop', '203.0.113.20'),
    DnsRecord::txt('@', 'v=spf1 include:_spf.example.com ~all'),
    DnsRecord::mx('@', 10, 'mail.acme.example.'),
);

// The add changed the zone's serial: read it again before the next edit.
$zone = Whm::dns()->zone('acme.example');

// first() returns null when there's no such record.
if (($www = $zone->first('www', 'A')) !== null) {
    Whm::dns()->update('acme.example', $www->withData('203.0.113.30'));
}

if (($old = $zone->first('old', 'CNAME')) !== null) {
    Whm::dns()->remove('acme.example', $old);
}

Whm::dns()->create('acme.example', '203.0.113.10');   // adddns
Whm::dns()->reset('acme.example');                     // resetzone
Whm::dns()->delete('acme.example');                    // killdns
```

Record changes go through `mass_edit_dns_zone` with the zone's SOA serial. Records read from `zone()` carry that read's serial (`$record->zoneSerial`), and `update()`, `remove()` and `edit()` send it: if someone changed the zone in between, WHM refuses instead of editing whatever is now on that line. Records from two different reads can't be edited together. A pure `add()` (or a removal by raw line index) reads the current serial first; pass `serial:` to `edit()` to choose it yourself. Each method returns the new serial and dispatches `DnsZoneChanged`.

Factories: `a`, `aaaa`, `cname`, `mx`, `ns`, `txt` (split into strings of at most 255 bytes, never inside a multibyte character), `srv`, `caa`. Records read from `zone()` carry the `lineIndex` that `update()` and `remove()` need.

## Domains

```php
Whm::domains()->list();                     // Collection<DomainInfo> across the server
Whm::domains()->list('acme');               // one account's domains
Whm::domains()->find('shop.acme.example');  // ?DomainInfo: user, owner, type (main/addon/sub/parked), documentRoot, ipv4, phpVersion (WHM filters the list, so only that row comes back)
Whm::domains()->owner('acme.example');      // "acme" or null
Whm::domains()->userData('acme.example');   // Apache settings from domainuserdata

Whm::domains()->createSubdomain('blog.acme.example', 'public_html/blog');
Whm::domains()->createAlias('acme', 'acme.store');     // a parked domain on the account's main site
Whm::domains()->delete('blog.acme.example');           // returns "sub", "addon" or "parked"
```

## Usage

```php
$usage = Whm::usage()->account('acme');
$usage->disk?->percentUsed();               // 0-100, null when unlimited
$usage->bandwidth?->usedMegabytes();
$usage->isNearLimit(90);

Whm::usage()->disk();                       // Collection<DiskUsage> for every account (WHM's quota cache)
Whm::usage()->disk(fresh: true);            // bypass the cache; slower
Whm::usage()->bandwidth(month: 9, year: 2026, reseller: 'res1');   // accounts removed that month are left out; includeDeleted: true keeps them
Whm::usage()->bandwidthFor('acme');         // ?BandwidthUsage, with byDomain
Whm::usage()->all();                        // Collection<AccountUsage>, highest share of a limit first
Whm::usage()->nearLimit(90);                // accounts at or above 90% of their disk or bandwidth limit
```

All sizes are in bytes. WHM reports disk in KiB; the DTOs convert.

## Backups and restores

```php
Whm::backups()->dates();                          // ['2026-09-30', '2026-10-01', ...]
Whm::backups()->users('2026-10-01');              // ['acme' => 'active', ...]
$queueId = Whm::backups()->restore('acme', '2026-10-01', databases: true, mail: true);
Whm::backups()->queue()->stateOf('acme');         // pending, active, completed or null

$session = Whm::backups()->backupAccount('acme'); // pkgacct in the background
Whm::backups()->backupStatus($session);           // RUNNING, COMPLETED or FAILED
Whm::backups()->config();                         // the server's backup settings
```

An account's own backups (full backup to its home directory or FTP, restoring files and databases) are UAPI functions: `Whm::asUser('acme')->api()->backup()->fullbackupToHomedir()`.

## Resellers

```php
Whm::resellers()->list();
Whm::resellers()->create('res1', ownAccount: true);
Whm::resellers()->setPrivileges('res1', ['create-acct', 'suspend-acct', 'list-accts']);
Whm::resellers()->saveAcl('basic', ['create-acct', 'list-accts']);
Whm::resellers()->assignAcl('res1', 'basic');
Whm::resellers()->acls();                         // ['basic' => ['create-acct', 'list-accts'], ...]
Whm::resellers()->setLimits('res1', accounts: 25, diskMb: 51_200, bandwidthMb: 512_000);
Whm::resellers()->setLimits('res1', limitAccounts: false, limitResources: false); // back to unlimited
Whm::resellers()->setLimits('res1', diskMb: 20_480);    // the account limit keeps its current setting
Whm::resellers()->stats('res1');                  // ResellerStats: disk, bandwidth, owned accounts (with the reseller's own; removed ones only with includeDeleted: true)
Whm::resellers()->accountCounts('res1')->remaining();
Whm::resellers()->suspend('res1', 'Unpaid', lock: true);
Whm::resellers()->terminate('res1');              // deletes every account it owns
```

## SSL

```php
Whm::ssl()->runAutoSsl('acme');                   // after adding a domain
Whm::ssl()->autoSslProblems('acme');              // Collection<AutoSslProblem>: domain, problem, time
Whm::ssl()->install('acme.example', $certificate, $key, $caBundle);   // InstalledCertificate
```

## API tokens

```php
$created = Whm::tokens()->create('billing', ['create-acct', 'suspend-acct'], now()->addYear(), ['203.0.113.0/24']);
$created->token;                     // the secret, shown once: store it now

Whm::tokens()->list();               // Collection<ApiToken>: name, createdAt, expiresAt, privileges, allowedIps
Whm::tokens()->expiringWithin(14);
Whm::tokens()->revoke('old-token');
```

These manage the tokens of the connection's own user. `php artisan whm:token` warns before one expires.

## Transfers

Move accounts from another server with WHM's transfer system, as WHM's Transfer Tool does:

```php
use Itxshakil\CpanelWhm\Data\RemoteServer;
use Itxshakil\CpanelWhm\Data\TransferOptions;

$server = new RemoteServer('old.example.com', password: $rootPassword);   // or sshKeyName: 'migration'

$session = Whm::transfers()->migrate($server, ['acme', 'shop']);            // create, enqueue each, start

Whm::transfers()->state($session->id);           // TransferState: TransferInProgress, ..., Completed, Failed
Whm::transfers()->state($session->id)->isFinished();
```

Step by step, with options:

```php
$session = Whm::transfers()->createSession($server, new TransferOptions(lowPriority: true, transferThreads: 2));
Whm::transfers()->enqueueAccount($session->id, 'acme', localUser: 'acme2', options: ['skipbwdata' => true]);
Whm::transfers()->start($session->id);           // the transfer process id
Whm::transfers()->pause($session->id);
Whm::transfers()->abort($session->id);
```

- `RemoteServer` takes exactly one login method: `password` or `sshKeyName` (a key already stored in WHM, with `sshKeyPassphrase` if it has one). For a non-root `user`, add `rootPassword` and `rootEscalation: 'su'` or `'sudo'`. Secrets are masked in dumps, events and logs.
- `TransferOptions` sets every flag cPanel requires, with the Transfer Tool's defaults.
- Creating a session connects to and analyses the remote server, so it waits up to 300 seconds.
- `state()` returns `TransferState::Unknown` for a state newer than this package.

## Everything else: Whm::api()

Every other documented function has a generated, typed method. See [the generated API](api.md).

```php
Whm::api()->ipAddressManagement()->listips();
Whm::api()->dns()->addZoneKey(domain: 'acme.example', algoNum: 13, keyType: 'simple', active: true);
Whm::asUser('acme')->api()->email()->addPop(email: 'info', password: $password, quota: 1024);
```

## Events

The hand-written modules dispatch these after WHM confirms the change:

| Event | Fired by | WHM function | Properties |
| --- | --- | --- | --- |
| `AccountCreated` | `accounts()->create()` | `createacct` | `connection`, `account` (`CreatedAccount`, without its password) |
| `AccountRemoved` | `accounts()->remove()` | `removeacct` | `connection`, `user` |
| `AccountSuspended` | `suspensions()->suspend()` | `suspendacct` | `connection`, `user`, `reason`, `locked` |
| `AccountUnsuspended` | `suspensions()->unsuspend()` | `unsuspendacct` | `connection`, `user` |
| `AccountPackageChanged` | `accounts()->changePackage()` | `changepackage` | `connection`, `user`, `package` |
| `AccountModified` | `accounts()->modify()`, `changePrimaryDomain()`, `rename()`, `changeIp()` | `modifyacct`, `setsiteip` | `connection`, `user`, `changes` (the `modifyacct` parameters, secrets redacted) |
| `AccountPasswordChanged` | `accounts()->changePassword()` | `passwd` | `connection`, `user` (never the password) |
| `DnsZoneChanged` | `dns()->add()`, `update()`, `remove()`, `edit()` | `mass_edit_dns_zone` | `connection`, `zone`, `serial`, `added`, `edited`, `removed` |

Only those methods fire them. The same WHM function called through `Whm::api()`, `Whm::call()` or inside a `Whm::batch()` fires none of these, because the payload (a `CreatedAccount`, the record counts) is built by the module.

To catch every change, whichever path made it, listen to `WhmFunctionSucceeded`. It fires after every successful call that changes something, including the module calls above (alongside their own event, and before it):

```php
Event::listen(WhmFunctionSucceeded::class, function (WhmFunctionSucceeded $e) {
    if ($e->function === 'suspendacct') {
        Activity::log("Suspended {$e->params['user']} on {$e->connection}");   // params are already redacted
    }

    if ($e->uapi() === 'Email::add_pop') {
        Activity::log("Added mailbox {$e->params['email']} for {$e->params['cpanel.user']}");
    }
});
```

| Property | |
| --- | --- |
| `connection` | the connection name |
| `function` | the WHM function, such as `createacct` or `uapi_cpanel` |
| `params` | the normalised parameters, secrets redacted |
| `response` | WHM's answer, redacted |
| `uapi()` | `"Module::function"` when the call ran a UAPI function, otherwise null |

Reads never fire it, including UAPI reads such as `Email::list_pops`, and neither does a failed call. A batch fires one per command that succeeded and changed something, and none for the `batch` request itself.

They are a good fit for an audit log:

```php
Event::listen(AccountSuspended::class, fn ($e) => Activity::log("Suspended {$e->user}: {$e->reason}"));
```

The low-level `WhmRequestSending`, `WhmResponseReceived` and `WhmRequestFailed` fire for every call. `WhmRequestSending` fires once per attempt, so a retried read sends it more than once; `WhmRequestFailed` fires once, for the error the caller gets, never for an attempt a retry made up for. They carry redacted copies of the request and response: passwords, new API tokens and login URLs are masked, so they are safe for Telescope, queued listeners and logs.

## Retries and caching

Read-only functions (WHM marks about 240 of them, e.g. `listaccts`, `accountsummary`, `version`) are retried after a connection error or an HTTP 5xx, twice by default with a short back-off. A function that changes something is never retried, so an account can't be created twice. See [configuration](configuration.md#retries).

```php
Whm::cache(300)->accounts()->list();        // cached for 5 minutes
Whm::cache(now()->addHour(), 'redis')->packages()->list();
```

`cache()` returns a copy of the client; only read-only calls are cached, and failures never are. `verify_new_username` and the job status polls (`get_pkgacct_session_state`, `get_transfer_session_state`, `restore_queue_state`) are never cached, DNS edits read the zone's serial uncached, and `withoutCache()` gives you an uncached copy back. Cache keys include the server and user, not just the connection name.

A successful call that changes something (`create()`, `suspend()`, a batch, ...) drops that server's cached reads, so `Whm::cache(300)->accounts()->list()` never shows an account list from before your own change. The drop happens in the store set as `cpanel-whm.cache.store`; if you cache with an explicit store (`Whm::cache(300, 'redis')`), write through `Whm::cache(300, 'redis')` too, or call `flushCache()` on it. After a change made elsewhere (WHM's UI, another app), call `Whm::flushCache()` or `Whm::connection('ca-1')->flushCache()`.

## Batches

`Whm::batch()` sends several functions in one request through WHM's `batch` function:

```php
$results = Whm::batch()
    ->add('accountsummary', ['user' => 'acme'])
    ->add('showbw', ['searchtype' => 'user', 'search' => 'acme'])
    ->abortOnError()              // optional: stop at the first failure
    ->send();

$results[0]->get('acct.0.domain');   // one WhmResponse per command, in order
$results->successful();              // every command ran and succeeded
$results->failures();                // [index => WhmCommandFailed|WhmPermissionDenied|UapiCallFailed]
$results->throw();                   // throw the first failure, or when WHM answered fewer commands than sent
```

Parameters are normalised like `Whm::call()`. A `uapi_cpanel` or `cpanel` command whose cPanel function failed is a failure too (`UapiCallFailed`), as it is for a single call. A failed command does not throw from `send()`; only a failure of the batch request itself does. WHM marks the whole batch failed when one command fails, but as long as it answers every command the batch counts as a response: `WhmResponseReceived` fires, not `WhmRequestFailed`, and a raw `Whm::call('batch', …)` returns it too. The batch is sent as POST and is never retried or cached, whatever its commands are. Secrets inside commands are masked in events and logs.

## Macros

Every module is macroable:

```php
use Itxshakil\CpanelWhm\Modules\Accounts;

Accounts::macro('ownedBy', fn (string $owner) => $this->search($owner, SearchType::Owner, exact: true));
```

## Health checks

With [spatie/laravel-health](https://spatie.be/docs/laravel-health) installed:

```php
use Itxshakil\CpanelWhm\Health\WhmCheck;
use Spatie\Health\Facades\Health;

Health::checks([
    WhmCheck::new()->warnWhenSlowerThan(1500)->failWhenTokenExpiresWithin(7),
    WhmCheck::new()->connection('ca-1'),
]);
```

The check calls `version` once, without retries, so the response time is one request's. On failure the short summary names the cause (`Token rejected`, `Missing privilege`, `Unreachable`, `HTTP 502`, `Not configured` or `WHM error`) and the message carries the exception's hint.

## Outgoing mail per account

```php
Whm::usage()->mail(now()->subDay());   // Collection<MailStats>, most failures first: user, sent, failed, reachedHourlyLimit, ...
```

## Queued jobs

Wrong settings don't fix themselves on a retry. This middleware fails the job at once instead:

```php
use Itxshakil\CpanelWhm\Queue\FailWhenMisconfigured;

public function middleware(): array
{
    return [new FailWhenMisconfigured];
}
```
