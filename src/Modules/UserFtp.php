<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\CreatedFtpAccount;
use Itxshakil\CpanelWhm\Data\FtpAccount;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Support\Passwords;
use SensitiveParameter;

/**
 * FTP accounts of one cPanel account: Whm::asUser('acme')->ftp()->list().
 * A login is always written in full, name@domain. Without the domain cPanel
 * would act on the main domain, which can be another login.
 */
class UserFtp extends UserModule
{
    /**
     * @return Collection<int, FtpAccount>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function list(): Collection
    {
        return collect(self::rows($this->user->api()->ftp()->listFtpWithDisk()->data))->map(FtpAccount::fromArray(...))->values();
    }

    /**
     * Without a password a strong one is generated; CreatedFtpAccount::$password
     * holds the one it was created with.
     *
     * @param  string  $directory  the only folder the login can see, relative to the home directory
     * @param  int|null  $quotaMegabytes  null for no limit
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function create(string $login, string $directory, #[SensitiveParameter] ?string $password = null, ?int $quotaMegabytes = null): CreatedFtpAccount
    {
        [$user, $domain] = self::split($login);

        $password ??= Passwords::generate();

        $result = $this->user->api()->ftp()->addFtp(user: $user, disallowdot: false, domain: $domain, homedir: $directory, pass: $password, quota: $quotaMegabytes ?? 0);

        return new CreatedFtpAccount("{$user}@{$domain}", $password, $result);
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function changePassword(string $login, #[SensitiveParameter] string $password): UapiResult
    {
        [$user, $domain] = self::split($login);

        return $this->user->api()->ftp()->passwd(pass: $password, user: $user, domain: $domain);
    }

    /**
     * @param  int|null  $megabytes  null for no limit
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function setQuota(string $login, ?int $megabytes): UapiResult
    {
        [$user, $domain] = self::split($login);

        return $this->user->api()->ftp()->setQuota(user: $user, domain: $domain, quota: $megabytes ?? 0);
    }

    /**
     * @param  bool  $deleteFiles  also delete the login's folder and everything in it
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function delete(string $login, bool $deleteFiles = false): UapiResult
    {
        [$user, $domain] = self::split($login);

        return $this->user->api()->ftp()->deleteFtp(user: $user, destroy: $deleteFiles, domain: $domain);
    }

    /**
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException when the login isn't name@domain
     */
    private static function split(string $login): array
    {
        $at = strrpos($login, '@');

        if ($at === false || trim(substr($login, 0, $at)) === '' || trim(substr($login, $at + 1)) === '') {
            throw new InvalidArgumentException("An FTP login is written as name@domain; got [{$login}].");
        }

        return [trim(substr($login, 0, $at)), trim(substr($login, $at + 1))];
    }
}
