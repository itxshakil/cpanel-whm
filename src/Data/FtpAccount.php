<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * An FTP account, from UAPI Ftp::list_ftp_with_disk.
 */
final readonly class FtpAccount
{
    /**
     * @param  string  $login  what the user signs in with, e.g. deploy@example.com
     * @param  string  $type  sub, main, anonymous or logaccess
     * @param  float|null  $quotaMegabytes  null when unlimited
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $login,
        public string $directory,
        public string $type,
        public ?float $usedMegabytes,
        public ?float $quotaMegabytes,
        public array $raw,
    ) {}

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $used = $row['_diskused'] ?? $row['diskused'] ?? null;
        $quota = $row['_diskquota'] ?? $row['diskquota'] ?? null;

        return new self(
            login: Value::string($row['serverlogin'] ?? $row['login'] ?? null) ?? '',
            directory: Value::string($row['dir'] ?? null) ?? '',
            type: Value::string($row['accttype'] ?? null) ?? '',
            usedMegabytes: is_numeric($used) ? (float) $used : null,
            quotaMegabytes: is_numeric($quota) && (float) $quota > 0 ? (float) $quota : null,
            raw: $row,
        );
    }
}
