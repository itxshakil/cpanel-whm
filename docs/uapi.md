# UAPI through WHM

cPanel's own API (UAPI) normally needs a cPanel token per account. WHM's `uapi_cpanel` runs any UAPI function as an account using your WHM token instead, and this package uses it:

```php
$result = Whm::asUser('acme')->uapi('Email', 'list_pops', ['regex' => 'info']);

$result->successful;   // true
$result->data;         // the function's data, as documented for that UAPI function
$result->get('0.email');
$result->toArray();
$result->warnings;     // list<string>
$result->messages;
```

Calls are sent as POST, so passwords you pass (for example to `Email::add_pop`) never appear in a URL.

Almost every documented UAPI function (680 of 693) also has a typed method, one accessor per module. The rest take a JSON body or a file upload; see [sessions](#sessions).

```php
Whm::asUser('acme')->api()->email()->listPops(regex: 'info');
Whm::asUser('acme')->api()->email()->addPop(email: 'info', password: $password, quota: 1024);
```

See [the generated API](api.md).

## Email, MySQL, subdomains and backups, with typed results

The areas most apps need have hand-written helpers on top of the generated methods:

```php
$email = Whm::asUser('acme')->email();

$email->list();                                  // Collection<EmailAccount>, without the main account's system mailbox
$email->find('info@acme.example');               // ?EmailAccount
$created = $email->create('info@acme.example', quotaMegabytes: 1024);
$created->password;                              // generated when you pass none; show or send it once
$email->changePassword('info@acme.example', $password);
$email->setQuota('info@acme.example', null);     // null = unlimited
$email->suspendLogin('info@acme.example');       // and unsuspendLogin, suspendIncoming, unsuspendIncoming
$email->delete('info@acme.example');

$email->forwarders('acme.example');              // Collection<EmailForwarder>
$email->addForwarder('info@acme.example', 'ops@example.com');
$email->deleteForwarder('info@acme.example', 'ops@example.com');

$mysql = Whm::asUser('acme')->mysql();

$mysql->databases();                             // Collection<MysqlDatabase>: name, diskUsageBytes, users
$mysql->users();                                 // Collection<MysqlUser>: name, shortName, databases
$mysql->createDatabase('acme_shop');
$user = $mysql->createUser('acme_app');          // CreatedMysqlUser, with a generated password
$mysql->grant('acme_app', 'acme_shop');          // ALL PRIVILEGES, or ['SELECT', 'INSERT', ...]
$mysql->revoke('acme_app', 'acme_shop');
$mysql->changePassword('acme_app', $password);
$mysql->deleteUser('acme_app');
$mysql->deleteDatabase('acme_shop');

$subdomains = Whm::asUser('acme')->subdomains();

$subdomains->list();                             // Collection<Subdomain>: domain, label, rootDomain, documentRoot
$subdomains->add('shop', 'acme.example', 'public_html/shop');   // document root relative to home; cPanel picks one when omitted
$subdomains->delete('shop.acme.example');

$backups = Whm::asUser('acme')->backups();

$backups->list();                                // Collection<AccountBackup>: date, createdAt and file of the server's own backups
$pid = $backups->toHomeDirectory('ops@acme.example');   // starts a full backup in the background; the email hears when it ends
```

- `EmailAccount` has `address`, `user`, `domain`, `usedBytes`, `quotaBytes` (null when unlimited), `percentUsed()`, `loginSuspended`, `incomingSuspended`, `outgoingSuspended`, `outgoingHeld`, `modifiedAt` and `raw`.
- Mailbox addresses are always full (`info@acme.example`). An address without a domain throws `InvalidArgumentException` before anything is sent.
- MySQL names are sent as given. When the server prefixes database names (cPanel's default), they must start with the account's username and an underscore.
- Changes return the `UapiResult`; failures throw `UapiCallFailed` as usual. All four modules are macroable.
- `backups()->toScp()` copies a backup to another server with an SSH key. The password and FTP versions are under `Whm::asUser('acme')->api()->backup()`.

## Two levels of failure

`uapi_cpanel` can succeed at the WHM level while the UAPI function inside it fails. The package checks both:

- WHM refused the call (bad user, no privilege): `WhmCommandFailed` / `WhmPermissionDenied`.
- The UAPI function failed (`data.uapi.status = 0`): `UapiCallFailed`, with `errors()`, `module()`, `function()` and the full `result()`.

The same check runs for `Whm::call('uapi_cpanel', ...)` and for WHM's `cpanel` function (`Whm::api()->apiDevelopmentTools()->cpanel(...)`), which reports a failed UAPI or cPanel API 2 function as `UapiCallFailed` too.

```php
try {
    Whm::asUser('acme')->uapi('Email', 'add_pop', ['email' => 'info', 'password' => $password]);
} catch (UapiCallFailed $e) {
    $e->errors();   // ['The account info@acme.example already exists!']
}
```

## Useful modules

`Email`, `Mysql`, `SSL`, `DomainInfo`, `SubDomain`, `Backup`, `Quota`, `ResourceUsage`, `StatsBar`. Function names and parameters are in the [cPanel UAPI docs](https://api.docs.cpanel.net/cpanel/introduction).

## Files

```php
$files = Whm::asUser('acme')->files();

// use Itxshakil\CpanelWhm\Data\Upload;
$files->list('public_html', hidden: true);            // Collection<FileEntry>
$files->read('public_html/robots.txt');
$files->write('public_html/robots.txt', "User-agent: *\n");
$files->upload('/tmp/site.zip', 'public_html');        // or an Upload::fromContents(...)
$files->extract('public_html/site.zip', 'public_html');
$files->trash(['public_html/old', 'public_html/site.zip']);
```

Paths are relative to the home directory unless they start with `/`. They are sent as given, so check any part that comes from a visitor. An upload cPanel refuses (a virus, a full disk, a file that exists) throws `UapiCallFailed` with its reason. `delete()` and `trash()` refuse the home directory itself, anything outside it, and paths with `..`.

## Domains, web apps, cron and FTP

```php
foreach (Whm::asUser('acme')->domains()->all() as $domain) {   // main, addon, sub and parked, in one call
    $domain->domain;                                   // "shop.example"
    $domain->type;                                     // "addon"
    $domain->folder();                                 // "shop", ready for files(); null when it is outside the home directory
}

Whm::asUser('acme')->domains()->addAlias('acme.net');
Whm::asUser('acme')->domains()->addAddon('shop.example', 'shop', 'shop.example');

$apps = Whm::asUser('acme')->webApps();
$app = $apps->stageFromGit('shop', 'https://github.com/acme/shop.git');
$apps->configure($app->name, ['startup_command' => 'npm run start']);
$apps->deploy($app->name);                             // runs in the background
$apps->find($app->name)?->status;

$cron = Whm::asUser('acme')->cron();
$key = $cron->add('0 3 * * *', 'php ~/backup.php');
$cron->delete($key);                                   // or a CronJob from $cron->list()

Whm::asUser('acme')->ftp()->create('deploy@acme.example', 'public_html')->password;   // generated when you pass none
Whm::asUser('acme')->backups()->toScp('backup.example', keyName: 'nightly', directory: '/backups');
Whm::asUser('acme')->resourceUsage();                  // Collection<ResourceUsage>
```

Cron jobs use cPanel API 2. cPanel has deprecated it, but UAPI has no cron functions. For another API 2 function, use `Whm::asUser('acme')->api2('Module', 'function', [...])`; its rows are in `->data`.

In a queued job, give the slow calls a timeout below the job's own: `stageFromGit(..., timeout: 90)` (300 seconds by default), `stageFromArchive()`, `deploy()` and `redeploy()`. Signing in uses the connection's timeout, which `Whm::timeout(15)->asUser('acme')` lowers.

Web apps need cPanel & WHM 138, and `files()->delete()` needs 136. On an older server they fail with cPanel's own error.

## Sessions

WHM can't pass on a file, a JSON body or a few other calls. For those the package signs in to cPanel itself with a one-time login from WHM. `files()->upload()`, `extract()`, `trash()` and `webApps()->deploy()` do it on their own. For your own calls:

```php
$user = Whm::asUser('acme')->session();                // one login for everything called on it
$user->uapi('WebApp', 'deploy', ['name' => 'shop']);

Whm::asUser('acme')->uapiJson('Personalization', 'set', ['personalization' => ['theme' => 'dark']]);
Whm::asUser('acme')->uapi('SSL', 'upload_cert', ['crt' => Upload::fromPath('/tmp/site.crt')]);
```

The app must reach the server's cPanel port (2083) as well as WHM's. The connection's TLS settings apply to both. This package never logs the login's address, puts it in an event or an error, or dumps it. Laravel's own HTTP client events do carry it, so if a tool records outgoing requests (Telescope's HTTP client watcher, for example), leave out URLs with `/cpsess`.

## Without WHM access

A connection with `'api' => 'cpanel'` uses one account's own token:

```php
// config/cpanel-whm.php
'acme' => ['api' => 'cpanel', 'host' => 'server.example.com', 'user' => 'acme', 'token' => env('ACME_TOKEN')],
```

```php
Whm::cpanel('acme')->files()->upload('/tmp/site.zip');
```
