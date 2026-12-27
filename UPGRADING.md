# Upgrading

## From 0.5 to 1.0

Most apps need no change. Check these:

- **`asUser()->backups()->list()` returns `AccountBackup` objects**, not date strings.
  Use `->pluck('date')` for the old list.
- **`accounts()->modify()` can throw `AccountChangeRefused`** when WHM reports success but warns that it refused a change.
  It extends `WhmCommandFailed`, and `AccountModified` no longer fires for such a call.
- **`AccountNotFound` is thrown in more cases**: WHM's "because they do not exist" and "is not a valid username on this system" used to be a plain `WhmCommandFailed`, which it extends.
- **The package requires Laravel's components instead of `laravel/framework`.**
  Nothing changes in a Laravel app.
- **For `WHM_READ_ONLY`**, nothing is needed: the switch is a new top-level key, so it also works with a config you published earlier.
- **If you extended `Modules\CpanelUser`** and override `uapi()`, add its new `?int $timeout = null` parameter.
- **If you implement `Contracts\WhmClient` yourself**, add `callJson()` and `signedInAs()`.
- **If you build `CpanelUser` yourself**, use `Whm::asUser()` instead.

You can delete your own code for read-only servers (`'read_only' => true`), file uploads (`asUser()->files()`), customer-safe messages (`publicMessage()`) and free usernames (`accounts()->suggestUsername()`).
