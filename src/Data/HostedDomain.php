<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * A domain of one account and the folder it is served from, from UAPI DomainInfo::domains_data.
 */
final readonly class HostedDomain
{
    /**
     * @param  string  $type  main, addon, sub or parked (an alias)
     * @param  string|null  $documentRoot  the absolute path; an alias has the main domain's
     * @param  string|null  $homeDirectory  the account's home directory, which isn't always under /home
     * @param  array<array-key, mixed>  $raw  empty for an alias: cPanel sends only its name
     */
    public function __construct(
        public string $domain,
        public string $type,
        public ?string $documentRoot,
        public ?string $homeDirectory,
        public ?string $ip,
        public ?string $phpVersion,
        public array $raw = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row, string $type): self
    {
        return new self(
            domain: mb_strtolower(Value::string($row['domain'] ?? null) ?? ''),
            type: $type,
            documentRoot: Value::string($row['documentroot'] ?? null),
            homeDirectory: Value::string($row['homedir'] ?? null),
            ip: Value::string($row['ip'] ?? null),
            phpVersion: Value::string($row['phpversion'] ?? null),
            raw: $row,
        );
    }

    /**
     * The folder relative to the home directory, as files() takes it: "public_html".
     * "" for the home directory itself, null when it lies outside or cPanel didn't say.
     */
    public function folder(): ?string
    {
        if ($this->documentRoot === null || $this->homeDirectory === null) {
            return null;
        }

        $root = rtrim($this->documentRoot, '/');
        $home = rtrim($this->homeDirectory, '/');

        return match (true) {
            $root === $home => '',
            str_starts_with($root, "{$home}/") => substr($root, strlen($home) + 1),
            default => null,
        };
    }

    public function isMain(): bool
    {
        return $this->type === 'main';
    }

    public function isAddon(): bool
    {
        return $this->type === 'addon';
    }

    public function isSubdomain(): bool
    {
        return $this->type === 'sub';
    }

    public function isAlias(): bool
    {
        return $this->type === 'parked';
    }
}
