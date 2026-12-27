<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * An alias (parked) or addon domain of one account.
 */
final readonly class AccountDomain
{
    /**
     * @param  string  $documentRoot  the absolute path
     * @param  string|null  $subdomain  the full subdomain an addon domain sits on; null for an alias
     * @param  string|null  $key  cPanel's "domainkey", which deletes an addon domain; null for an alias
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $domain,
        public string $documentRoot,
        public ?string $subdomain,
        public ?string $key,
        public array $raw,
    ) {}

    public function isAddon(): bool
    {
        return $this->key !== null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            domain: Value::string($row['domain'] ?? null) ?? '',
            documentRoot: Value::string($row['dir'] ?? null) ?? '',
            subdomain: Value::string($row['fullsubdomain'] ?? null),
            key: Value::string($row['domainkey'] ?? null),
            raw: $row,
        );
    }
}
