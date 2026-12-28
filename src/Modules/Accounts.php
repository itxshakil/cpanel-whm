<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\Account;
use Itxshakil\CpanelWhm\Data\CreatedAccount;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Enums\SearchType;
use Itxshakil\CpanelWhm\Events\AccountCreated;
use Itxshakil\CpanelWhm\Events\AccountModified;
use Itxshakil\CpanelWhm\Events\AccountPackageChanged;
use Itxshakil\CpanelWhm\Events\AccountPasswordChanged;
use Itxshakil\CpanelWhm\Events\AccountRemoved;
use Itxshakil\CpanelWhm\Exceptions\AccountChangeRefused;
use Itxshakil\CpanelWhm\Exceptions\AccountNotFound;
use Itxshakil\CpanelWhm\Exceptions\InvalidUsername;
use Itxshakil\CpanelWhm\Exceptions\NoUsernameAvailable;
use Itxshakil\CpanelWhm\Exceptions\WhmCommandFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Exceptions\WhmPermissionDenied;
use Itxshakil\CpanelWhm\Support\Filter;
use Itxshakil\CpanelWhm\Support\Passwords;
use Itxshakil\CpanelWhm\Support\Redactor;
use Itxshakil\CpanelWhm\Support\UsernameRules;
use Itxshakil\CpanelWhm\WhmResponse;
use SensitiveParameter;

/**
 * cPanel accounts: createacct, listaccts, accountsummary, removeacct, passwd,
 * changepackage, modifyacct, verify_new_username.
 */
class Accounts extends Module
{
    /**
     * createacct sets up DNS, mail, DKIM and the home directory, and can take
     * well over the default timeout on a busy server.
     */
    public const int CREATE_TIMEOUT = 120;

    /**
     * "You cannot change backup settings." and the like. Other warnings are advice.
     */
    private const string REFUSED_CHANGE = '/\byou (?:cannot|can not|can\'t|may not|do not have permission to|are not (?:allowed|permitted|authorized) to)\b/i';

    private const int SUGGESTION_ATTEMPTS = 10;

    /** Seconds the WHM server's clock may run behind this one. */
    private const int CLOCK_SKEW = 300;

    /**
     * Create an account. The username is checked against cPanel's rules first.
     * Without a password, a strong one is generated; CreatedAccount::$password
     * holds the one the account was created with.
     *
     * Without $timeout, createacct gets at least CREATE_TIMEOUT seconds. In a
     * queued job, pass one below the queue's retry_after, so a second worker
     * can't start the same creation while the first request is still running.
     *
     * @throws InvalidUsername
     * @throws InvalidArgumentException when $timeout is below 1
     * @throws WhmException
     */
    public function create(NewAccount $account, ?int $timeout = null): CreatedAccount
    {
        if ($timeout !== null && $timeout < 1) {
            throw new InvalidArgumentException("A createacct timeout must be at least 1 second, {$timeout} given.");
        }

        // WHM does not return a password it generates, so one is generated here
        // and handed back on CreatedAccount. An as-given account leaves that to WHM.
        $password = $account->givenPassword() ?? ($account->asGiven ? null : Passwords::generate());
        $params = ($password === null ? $account : $account->withPassword($password))->toParams();

        $response = $this->client->call('createacct', $params, HttpMethod::Post, $timeout ?? max(self::CREATE_TIMEOUT, $this->client->config()->timeout));

        $username = $params['username'] ?? '';
        $domain = $params['domain'] ?? null;

        $created = CreatedAccount::fromResponse($response, is_string($username) ? $username : '', is_string($domain) ? $domain : null, $password);

        $this->client->dispatch(new AccountCreated($this->client->config()->name, $created->withoutPassword()));

        return $created;
    }

    /**
     * create(), made safe to call from a job that may time out. createacct can
     * take minutes, and WHM may have created the account although no usable
     * answer came back: the connection dropped after the request was sent
     * (WhmConnectionFailed::mayHaveReachedServer()), a proxy answered HTTP 5xx,
     * or the answer was cut short. The account is then looked up: if it exists
     * with the requested domain it is returned with $recovered = true and the
     * password the request carried, and AccountCreated fires as usual.
     *
     * An account that was there before the call is never returned: its owner's
     * password isn't the one in this request.
     *
     * The original exception is rethrown when nothing could have reached WHM,
     * when no account was found, when the name belongs to another domain or an
     * older account, or when the lookup failed too.
     *
     * @param  int|null  $timeout  seconds for createacct; see create()
     *
     * @throws InvalidUsername
     * @throws InvalidArgumentException when $timeout is below 1
     * @throws WhmException
     */
    public function createOrRecover(NewAccount $account, ?int $timeout = null): CreatedAccount
    {
        // The password must be known before sending, so a recovered account can hand it back.
        $password = $account->givenPassword() ?? Passwords::generate();
        $account = $account->withPassword($password);
        $startedAt = CarbonImmutable::now();

        try {
            return $this->create($account, $timeout);
        } catch (WhmConnectionFailed|WhmHttpError $exception) {
            $existing = $this->madeByLostCall($account, $exception, $startedAt) ?? throw $exception;
            $created = CreatedAccount::recovered($existing, $password);

            $this->client->dispatch(new AccountCreated($this->client->config()->name, $created->withoutPassword()));

            return $created;
        }
    }

    /**
     * The account a createacct without a usable answer made after all, or null.
     */
    private function madeByLostCall(NewAccount $account, WhmConnectionFailed|WhmHttpError $exception, CarbonImmutable $startedAt): ?Account
    {
        // An unreadable answer comes with a status below 400; 4xx means WHM refused the request.
        $mayHaveRun = $exception instanceof WhmConnectionFailed
            ? $exception->mayHaveReachedServer()
            : $exception->status() >= 500 || $exception->status() < 400;

        if (! $mayHaveRun) {
            return null;
        }

        $params = $account->toParams();
        $username = is_string($params['username'] ?? null) ? $params['username'] : '';
        $domain = is_string($params['domain'] ?? null) ? $params['domain'] : null;

        try {
            // Uncached: a cached "no such account" from before the call would hide the new one.
            $existing = $this->client->withoutCache()->accounts()->find($username);
        } catch (WhmException) {
            // The first error says what matters: WHM may have made the account.
            return null;
        }

        if (! $existing instanceof Account || ($domain !== null && mb_strtolower($existing->domain) !== $domain)) {
            return null;
        }

        // A lost connection without a date was always taken as ours. A 5xx can come from a
        // proxy that never passed the call on, so there the date has to prove it.
        if (! $existing->createdAt instanceof CarbonImmutable) {
            return $exception instanceof WhmConnectionFailed ? $existing : null;
        }

        return $existing->createdAt->lessThan($startedAt->subSeconds(self::CLOCK_SKEW)) ? null : $existing;
    }

    /**
     * Every account, optionally narrowed with a WHM output filter.
     *
     * @return Collection<int, Account>
     *
     * @throws WhmException
     */
    public function list(?Filter $filter = null): Collection
    {
        return $this->listWith($filter?->toParams() ?? []);
    }

    /**
     * listaccts' own search: by user, domain, owner, IP or package.
     *
     * @return Collection<int, Account>
     *
     * @throws WhmException
     */
    public function search(string $term, SearchType $by = SearchType::User, bool $exact = false): Collection
    {
        return $this->listWith([
            'searchtype' => $by->value,
            'search' => $exact ? $term : preg_quote($term, null),
            'searchmethod' => $exact ? 'exact' : 'regex',
        ]);
    }

    /**
     * One account's summary, or null when it does not exist.
     *
     * @throws WhmException
     */
    public function find(string $user): ?Account
    {
        try {
            $response = $this->client->call('accountsummary', ['user' => UsernameRules::normalise($user)]);
        } catch (AccountNotFound) {
            return null;
        } catch (WhmCommandFailed $whmCommandFailed) {
            // accountsummary is about one account, so any "does not exist" means that one.
            if ($this->isMissingAccount($whmCommandFailed->reason())) {
                return null;
            }

            throw $whmCommandFailed;
        }

        $rows = $this->rows($response->get('acct'));

        return $rows === [] ? null : Account::fromArray($rows[0]);
    }

    /**
     * @throws WhmException
     */
    public function exists(string $user): bool
    {
        return $this->find($user) instanceof Account;
    }

    /**
     * Whether WHM would accept this username for a new account. Local rules are
     * checked first, so an obviously bad name costs no request.
     *
     * @throws WhmException when WHM cannot be reached
     */
    public function isUsernameAvailable(string $username): bool
    {
        if (! UsernameRules::passes($username)) {
            return false;
        }

        try {
            return $this->client->call('verify_new_username', ['user' => UsernameRules::normalise($username)])->successful();
        } catch (WhmPermissionDenied $whmPermissionDenied) {
            // A token without the privilege must not read as "name taken".
            throw $whmPermissionDenied;
        } catch (WhmCommandFailed) {
            return false;
        }
    }

    /**
     * A free username made from an email address, a domain or a name. It keeps to
     * eight characters, since some servers require the first eight to be unique.
     *
     * @param  (Closure(string): bool)|null  $isTaken  also skip names your own records hold, such as those of removed accounts
     *
     * @throws NoUsernameAvailable when no free name was found
     * @throws WhmException when WHM cannot be reached
     */
    public function suggestUsername(string $from, ?Closure $isTaken = null): string
    {
        // The part before "@" or the first dot, in plain letters: "Zoë.Smith@x.com" gives "zoesmith".
        $name = str_contains($from, '@') ? Str::before($from, '@') : Str::before((string) preg_replace('/^www\./i', '', trim($from)), '.');
        $base = substr((string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($name))), 0, 8);

        for ($attempt = 0; $attempt < self::SUGGESTION_ATTEMPTS; $attempt++) {
            $candidate = $attempt === 0 ? $base : substr($base, 0, 4).mb_strtolower(Str::random(4));

            // A digit or "test" at the start is refused; a letter in front fixes both.
            if (! UsernameRules::passes($candidate)) {
                $candidate = substr('u'.$candidate, 0, 8);
            }

            if (UsernameRules::passes($candidate) && ! ($isTaken instanceof Closure && $isTaken($candidate)) && $this->isUsernameAvailable($candidate)) {
                return $candidate;
            }
        }

        throw NoUsernameAvailable::after(self::SUGGESTION_ATTEMPTS);
    }

    /**
     * Delete an account and its data. This cannot be undone.
     *
     * @throws WhmException
     */
    public function remove(string $user, bool $keepDns = false): WhmResponse
    {
        $user = UsernameRules::normalise($user);

        $response = $this->client->call('removeacct', [
            'user' => $user,
            'keepdns' => $keepDns ? 1 : 0,
        ], HttpMethod::Post);

        $this->client->dispatch(new AccountRemoved($this->client->config()->name, $user));

        return $response;
    }

    /**
     * Delete an account unless it is already gone, for jobs that may run twice.
     * True when this call removed it, false when WHM had no such account (no
     * AccountRemoved event then: nothing changed).
     *
     * @throws WhmException
     */
    public function removeIfExists(string $user, bool $keepDns = false): bool
    {
        try {
            $this->remove($user, $keepDns);
        } catch (AccountNotFound) {
            return false;
        }

        return true;
    }

    /**
     * Change the account's password. Sent as a POST body, never in the URL.
     *
     * @throws WhmException
     */
    public function changePassword(string $user, #[SensitiveParameter] string $password, bool $syncDatabasePasswords = false): WhmResponse
    {
        $user = UsernameRules::normalise($user);

        $response = $this->client->call('passwd', [
            'user' => $user,
            'password' => $password,
            'db_pass_update' => $syncDatabasePasswords ? 1 : 0,
        ], HttpMethod::Post);

        $this->client->dispatch(new AccountPasswordChanged($this->client->config()->name, $user));

        return $response;
    }

    /**
     * Move the account to another hosting package.
     *
     * @throws WhmException
     */
    public function changePackage(string $user, string $package): WhmResponse
    {
        $user = UsernameRules::normalise($user);

        $response = $this->client->call('changepackage', [
            'user' => $user,
            'pkg' => $package,
        ], HttpMethod::Post);

        $this->client->dispatch(new AccountPackageChanged($this->client->config()->name, $user, $package));

        return $response;
    }

    /**
     * Change account settings with modifyacct, e.g. ['CONTACTEMAIL' => '...', 'BACKUP' => 1].
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws AccountChangeRefused when WHM reports success but its warnings say it refused a change
     * @throws WhmException
     */
    public function modify(string $user, array $changes): WhmResponse
    {
        unset($changes['user']);
        $user = UsernameRules::normalise($user);

        $response = $this->client->call('modifyacct', ['user' => $user, ...$changes], HttpMethod::Post);
        $refused = array_filter($response->warnings(), static fn (string $warning): bool => preg_match(self::REFUSED_CHANGE, $warning) === 1);

        // WHM answers "success" even when it refused a change, and says so only in a warning.
        if ($refused !== []) {
            throw new AccountChangeRefused('modifyacct', implode(' ', $refused), $response);
        }

        $this->client->dispatch(new AccountModified($this->client->config()->name, $user, Redactor::redact($changes)));

        return $response;
    }

    /**
     * Change the account's main domain. WHM moves the DNS zone, the vhost and
     * mail to the new name; the old domain stops working on this account.
     *
     * @throws WhmException
     *
     * @see https://api.docs.cpanel.net/specifications/whm.openapi/account-management/accounts-modifyacct
     */
    public function changePrimaryDomain(string $user, string $domain): WhmResponse
    {
        return $this->modify($user, ['DNS' => mb_strtolower(rtrim(trim($domain), '.'))]);
    }

    /**
     * Rename the account. The new username is checked against cPanel's rules
     * first. Database and database user names that carry the old prefix are
     * renamed by WHM when database prefixing is on.
     *
     * @throws InvalidUsername
     * @throws WhmException
     *
     * @see https://api.docs.cpanel.net/specifications/whm.openapi/account-management/accounts-modifyacct
     */
    public function rename(string $user, string $newUsername): WhmResponse
    {
        return $this->modify($user, ['newuser' => UsernameRules::assertValid($newUsername)]);
    }

    /**
     * Move the account (and its domains) to another IP address on the server.
     *
     * @throws WhmException
     *
     * @see https://api.docs.cpanel.net/specifications/whm.openapi/ip-addresses/accounts-setsiteip
     */
    public function changeIp(string $user, string $ip): WhmResponse
    {
        $user = UsernameRules::normalise($user);

        $response = $this->client->call('setsiteip', ['user' => $user, 'ip' => trim($ip)], HttpMethod::Post);

        $this->client->dispatch(new AccountModified($this->client->config()->name, $user, ['ip' => trim($ip)]));

        return $response;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, Account>
     *
     * @throws WhmException
     */
    private function listWith(array $params): Collection
    {
        try {
            $response = $this->client->call('listaccts', $params);
        } catch (WhmCommandFailed $whmCommandFailed) {
            // WHM answers a search without matches as a failure.
            if (str_starts_with(mb_strtolower($whmCommandFailed->reason()), 'no accounts found')) {
                return new Collection;
            }

            throw $whmCommandFailed;
        }

        return collect($this->rows($response->get('acct')))->map(Account::fromArray(...))->values();
    }

    private function isMissingAccount(string $reason): bool
    {
        $reason = mb_strtolower($reason);

        return str_contains($reason, 'does not exist') || str_contains($reason, 'no such user');
    }
}
