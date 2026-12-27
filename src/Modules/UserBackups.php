<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use Itxshakil\CpanelWhm\Data\AccountBackup;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use SensitiveParameter;

/**
 * The account's own backups, through UAPI Backup:
 * Whm::asUser('acme')->backups()->toHomeDirectory().
 *
 * Server-wide backups and restores are under Whm::backups(). Copies to a
 * remote host (fullbackup_to_scp_with_key, _ftp, ...) are under
 * Whm::asUser('acme')->api()->backup().
 */
class UserBackups extends UserModule
{
    /**
     * The backups the account can see, oldest first. Entries without a date are left out.
     *
     * @return Collection<int, AccountBackup>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function list(): Collection
    {
        $entries = $this->user->api()->backup()->listBackups()->data;
        $timezone = $this->user->timezone();

        return collect(is_array($entries) ? $entries : [])
            ->map(static fn (mixed $entry): ?AccountBackup => AccountBackup::fromEntry($entry, $timezone))
            ->filter()
            ->unique(static fn (AccountBackup $backup): string => "{$backup->date}|{$backup->createdAt?->getTimestamp()}|{$backup->file}")
            ->sortBy(static fn (AccountBackup $backup): string => $backup->createdAt?->format('Y-m-d H:i:s') ?? $backup->date)
            ->values();
    }

    /**
     * Start a full backup into the home directory, as
     * backup-MM.DD.YYYY_HH-mm-ss_user.tar.gz. It runs in the background:
     * returns its process id, and $email gets a message when it finishes.
     *
     * @param  bool  $includeHomeDirectory  false leaves the home directory's files out
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function toHomeDirectory(?string $email = null, bool $includeHomeDirectory = true): ?string
    {
        $result = $this->user->api()->backup()->fullbackupToHomedir(
            email: $email,
            homedir: $includeHomeDirectory ? null : 'skip',
        );

        return Value::string(is_array($result->data) ? ($result->data['pid'] ?? null) : null);
    }

    /**
     * Start a full backup and copy it to another server with one of the
     * account's SSH keys. It runs in the background: returns its process id, and
     * $email gets a message when it finishes.
     *
     * @param  string  $keyName  a key from the account's SSH Access page
     * @param  string|null  $user  the login on the other server, when it differs from the account's name
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function toScp(
        string $host,
        string $keyName,
        #[SensitiveParameter] ?string $keyPassphrase = null,
        ?string $user = null,
        ?string $directory = null,
        ?int $port = null,
        ?string $email = null,
        bool $includeHomeDirectory = true,
    ): ?string {
        // Not the generated method: cPanel's spec requires a passphrase, but a key may have none.
        $result = $this->user->uapi('Backup', 'fullbackup_to_scp_with_key', [
            'host' => $host,
            'key_name' => $keyName,
            'key_passphrase' => $keyPassphrase,
            'user' => $user,
            'directory' => $directory,
            'port' => $port,
            'email' => $email,
            'homedir' => $includeHomeDirectory ? null : 'skip',
        ]);

        return Value::string($result->get('pid'));
    }
}
