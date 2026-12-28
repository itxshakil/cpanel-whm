# Errors

Every exception extends `Itxshakil\CpanelWhm\Exceptions\WhmException` and has `hint(): ?string`, a sentence on what to do next. Messages never contain the token, passwords or query strings.

```php
try {
    Whm::accounts()->create($account);
} catch (InvalidUsername $e) {
    // $e->rule(): "it cannot start with a number."
} catch (WhmCommandFailed $e) {
    // WHM ran createacct and said no: $e->reason(), $e->rawOutput()
} catch (WhmConnectionFailed $e) {
    // $e->mayHaveReachedServer(): WHM stopped answering after the call was sent,
    // so check whether the account exists before creating it again.
    // Accounts::createOrRecover() does that check for you, after a 5xx or cut-off answer too.
} catch (WhmException $e) {
    report($e);
}
```

| Exception | Meaning | Retry? |
| --- | --- | --- |
| `WhmConnectionFailed` | DNS, refused connection, TLS failure or timeout. `mayHaveReachedServer()` is true when the call was sent and WHM stopped answering (a read timeout, an empty reply). `curlError()` gives the cURL error number, and `getPrevious()` is a `TransportFailure` naming the HTTP client's exception class, with the URL's query string and the request left out. | Reads, yes. Writes: only when `mayHaveReachedServer()` is false; otherwise check first. |
| `WhmAuthenticationFailed` (extends `WhmHttpError`) | HTTP 401/403 | No: fix the token. |
| `WhmHttpError` | Other HTTP errors; `notJson` when the host answers with HTML. `status()`, and `body()` with the start of the response (up to 2,000 characters, secrets masked) | Only for 5xx. |
| `WhmCommandFailed` | `metadata.result = 0` | Depends on `reason()`. |
| `WhmPermissionDenied` (extends `WhmCommandFailed`) | The token's ACL doesn't allow the function | No: grant the privilege. |
| `AccountNotFound` (extends `WhmCommandFailed`) | The named cPanel account doesn't exist ("You do not have a user named …", "Account does not exist") | No. In a retried job, "already gone" may count as done. |
| `UapiCallFailed` | The cPanel function failed inside a successful `uapi_cpanel` or `cpanel` call, including raw `Whm::call()` | Depends on `failure()`, below. |
| `InvalidUsername` | A local username rule failed | No. |
| `NoUsernameAvailable` | `accounts()->suggestUsername()` found no free name | Ask for another name. |
| `InvalidConfiguration` | Missing host/token, unknown connection, cPanel port | No. |
| `AccountChangeRefused` (extends `WhmCommandFailed`) | `accounts()->modify()`: WHM reported success, but a warning says it refused a change | No. Other changes in the call may have been made. |
| `ReadOnlyConnection` | The connection is read-only and the call would change something. Nothing was sent | No. |
| `StrayWhmCall` | `Whm::fake()` got a call it has no answer for | Test setup. |

## Why a UAPI call failed

cPanel answers with a sentence. `failure()` reads the common ones, so you don't have to match strings:

```php
try {
    $files = Whm::asUser('acme')->files()->list('uploads');
} catch (UapiCallFailed $e) {
    $files = match ($e->failure()) {
        UapiFailure::Missing => collect(),      // no such file, folder, domain, ...
        default => throw $e,                    // AlreadyExists, LimitReached, FeatureDisabled, Unknown
    };
}
```

It knows cPanel's English wording. Another language or a new wording gives `Unknown`, so always handle that one.

## Warnings on success

WHM sometimes returns success while refusing part of a request, for example "You cannot change backup settings." `accounts()->modify()` throws `AccountChangeRefused` for wordings like that one. For other calls, check `$response->warnings()` when it matters.

## What to show a customer

`getMessage()` can name your server, a connection or another account. `publicMessage()` doesn't. For a failed UAPI call it is cPanel's own error, which cPanel writes for the account's user:

```php
catch (WhmException $e) {
    report($e);

    return back()->withErrors($e->publicMessage());
}
```
