## cPanel WHM (itxshakil/cpanel-whm)

- Use the `Itxshakil\CpanelWhm\Facades\Whm` facade, or inject `Itxshakil\CpanelWhm\Contracts\WhmClient`. Never call the WHM API with `Http::` directly.
- To work inside one cPanel account, use `Whm::asUser($user)` with its typed helpers before the generated UAPI methods: `email()`, `mysql()`, `domains()`, `subdomains()`, `files()`, `webApps()`, `cron()`, `ftp()`, `backups()`, `resourceUsage()`.
- Uploads, unpacking, JSON bodies and web app deploys sign in to cPanel by themselves. Never build a cPanel session or call ports 2082/2083 with `Http::`; for your own calls use `Whm::asUser($user)->session()`, `->uapiJson()` or an `Itxshakil\CpanelWhm\Data\Upload`.
- With one account's own API token and no WHM access, use a connection with `'api' => 'cpanel'` and `Whm::cpanel('name')`.
- `WHM_READ_ONLY=true` refuses every change with `ReadOnlyConnection`. Use it outside production; don't write your own guard.
- Never pass unchecked user input as a path, username or domain. `files()->delete()` and `trash()` refuse paths outside the home directory, other file methods don't.
- Prefer the hand-written modules, which return typed objects: `Whm::accounts()`, `suspensions()`, `packages()`, `quotas()`, `sessions()`, `server()`, `dns()`, `domains()`, `usage()`, `backups()`, `resellers()`, `ssl()`, `tokens()`, `transfers()`.
- For any other WHM function use the generated API with named arguments: `Whm::api()->dns()->addZoneKey(domain: ..., algoNum: 13, keyType: 'simple')`. For UAPI: `Whm::asUser($user)->api()->email()->addPop(email: ..., password: ...)`. Run `php artisan whm:functions <search>` (add `--uapi` for UAPI) to find the method. `Whm::call('function', [...])` is the last resort.
- Edit DNS with `Whm::dns()->add()/update()/remove()` and `DnsRecord::a()/mx()/txt()`; records to update or remove must come from `Whm::dns()->zone()`.
- Listen to `AccountCreated`, `AccountSuspended`, `DnsZoneChanged` and the other events in `Itxshakil\CpanelWhm\Events` instead of wrapping module calls. Only the hand-written modules fire them: `Whm::api()`, `Whm::call()` and `Whm::batch()` don't. To react to every change whichever path made it, listen to `WhmFunctionSucceeded` and check `$event->function` (or `$event->uapi()`, such as `Email::add_pop`); its parameters are already redacted, reads never fire it, and a batch fires one per successful command.
- Use `Whm::cache($seconds)` for read-only calls that pages repeat, such as package lists.
- Send several WHM functions in one request with `Whm::batch()->add($function, $params)->send()`; check `$results->failures()` or call `->throw()`, since a failed command does not throw from `send()`.
- Store the username from `CreatedAccount::$username`: WHM may rename the account. When no password is given, one is generated and returned in `CreatedAccount::$password`; show or send it once, never log it.
- Calls are GET for functions cPanel marks read-only and POST otherwise, and secrets are always POST. Don't pass `HttpMethod::Get` for writes; use `Whm::withHttpMethod(HttpMethod::Post)` only when a proxy or WAF needs every call to use one method.
- Catch `Itxshakil\CpanelWhm\Exceptions\WhmException` (or a subclass) around WHM calls; never let failures surface as generic errors. Show customers `$e->publicMessage()`, never `getMessage()`, which can name the server. `WhmCommandFailed::reason()` holds WHM's message, `UapiCallFailed::errors()` the UAPI errors.
- In tests, always use `Whm::fake([...])` with `Whm::response()`, `Whm::failure()`, `Whm::uapi()` or `Whm::fixture()` (from `php artisan whm:record`), and assert with `assertCalled()` / `assertNotCalled()`. Unfaked calls throw `StrayWhmCall`.
- In queued jobs, add the `Itxshakil\CpanelWhm\Queue\FailWhenMisconfigured` middleware. After a `WhmConnectionFailed`, check `mayHaveReachedServer()` before repeating a change.
- Diagnose connection problems with `php artisan whm:doctor`.
