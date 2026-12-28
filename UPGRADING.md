# Upgrading

## From 1.0 to 1.1

Nothing breaks. Two things to know:

- **`accounts()->createOrRecover()` no longer returns an account that existed before the call.**
  It compares WHM's creation date with the start of the call.
  If a test of yours fakes `accountsummary` for it, give the row a current `unix_startdate`.
- **If you extended `UserWebApps` or `Accounts`**, `stageFromArchive()`, `stageFromGit()`, `deploy()`, `redeploy()` and `createOrRecover()` have a new optional last parameter, `?int $timeout`.

## From 0.5 to 1.0

```bash
composer require itxshakil/cpanel-whm:^1.0
```

Most apps need no change. Check these:

- **`asUser()->backups()->list()` returns `AccountBackup` objects**, not date strings.
  Use `->pluck('date')->unique()->values()` for the old list.
- **`email()->forwarders()` had `address` and `destination` swapped.**
  They are now the right way round, so remove any code that swapped them back.
- **`Whm::cache()` now works on the database, Redis and new Laravel 13 default stores.**
  It used to keep old data after a change, or cache nothing at all.
- **`accounts()->modify()` can throw `AccountChangeRefused`** when WHM reports success but warns that it refused a change.
  It extends `WhmCommandFailed`, and `AccountModified` no longer fires for such a call.
- **`AccountNotFound` is thrown in more cases**: WHM's "because they do not exist" and "is not a valid username on this system" used to be a plain `WhmCommandFailed`, which it extends.
- **The package requires Laravel's components instead of `laravel/framework`.**
  Nothing changes in a Laravel app.
- **For `WHM_READ_ONLY`**, nothing is needed: the switch is a new top-level key, so it also works with a config you published earlier.
- **`Whm::call('cpanel', ...)` works.** It used to fail on every call, because WHM answers that function differently from all others.
- **`accounts()->search()` returns an empty collection when nothing matches**, and `packages()->info()` null for a missing package.
  Both used to throw.
- **More is masked in events, logs, `whm:call` and `whm:record`**: the text of files, web app variables, SSH passphrases and logins inside addresses.
  Calls that carry them are sent as POST. What your code gets back is unchanged.
- **A cPanel API 2 call that never ran now throws `UapiCallFailed`**, also through `Whm::call('cpanel', ...)`.
  It used to come back looking like an empty result.
- **`WhmFunctionSucceeded` no longer fires for a few plain reads** that cPanel's documentation doesn't mark as such, for example `backups()->dates()`.
- **`whm:usage --threshold=abc` is an error.** It used to mean 90.
- **If you extended a module**, two methods have a new optional last parameter: `CpanelUser::uapi()` (`?int $timeout`) and `Sessions::create()` (`?string $preferredDomain`).
- **If you implement `Contracts\WhmClient` yourself**, add the new methods.
- **If you build `CpanelUser` yourself**, use `Whm::asUser()` instead.

You can delete your own code for file uploads (`asUser()->files()`), customer-safe messages (`publicMessage()`) and free usernames (`accounts()->suggestUsername()`).

**Be careful before you delete your own read-only code.**
The package's switch is **off** unless you turn it on.
If your code refuses changes everywhere except production, set the same default first, or a staging app will start changing the real server:

```php
// config/cpanel-whm.php
'read_only' => env('WHM_READ_ONLY', env('APP_ENV', 'production') !== 'production'),
```

If your own code already reads `WHM_READ_ONLY`, the package now reads it too and throws `ReadOnlyConnection` before your code runs.
Catch that exception, or set `'read_only' => false` on the connection to keep only your own check.
