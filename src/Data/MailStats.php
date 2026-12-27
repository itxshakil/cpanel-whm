<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * One account's outgoing mail over a period, from emailtrack_user_stats.
 */
final readonly class MailStats
{
    /**
     * @param  bool  $reachedHourlyLimit  the account hit its limit of messages per hour
     * @param  bool  $reachedFailureLimit  the account hit its limit of failed and deferred messages
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $user,
        public ?string $domain,
        public int $sent,
        public int $delivered,
        public int $failed,
        public int $deferred,
        public int $bytes,
        public bool $reachedHourlyLimit,
        public bool $reachedFailureLimit,
        public array $raw,
    ) {}

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            user: Value::string($row['USER'] ?? null) ?? '',
            domain: Value::string($row['PRIMARY_DOMAIN'] ?? $row['DOMAIN'] ?? null),
            sent: Value::int($row['SENDCOUNT'] ?? null) ?? 0,
            delivered: Value::int($row['SUCCESSCOUNT'] ?? null) ?? 0,
            failed: Value::int($row['FAILCOUNT'] ?? null) ?? 0,
            deferred: Value::int($row['DEFERCOUNT'] ?? null) ?? 0,
            bytes: Value::int($row['TOTALSIZE'] ?? null) ?? 0,
            reachedHourlyLimit: Value::bool($row['REACHED_MAXEMAILS'] ?? false),
            reachedFailureLimit: Value::bool($row['REACHED_MAXDEFERFAIL'] ?? false),
            raw: $row,
        );
    }
}
