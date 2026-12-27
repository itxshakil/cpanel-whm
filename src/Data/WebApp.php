<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * A web application of one account, from UAPI WebApp::list and WebApp::stage.
 */
final readonly class WebApp
{
    /**
     * @param  string  $name  the name cPanel gave it, which can differ from the one asked for
     * @param  string|null  $status  e.g. deploying, running or errored
     * @param  array<array-key, mixed>  $raw  everything else: framework, health, last_deploy, suggested defaults, ...
     */
    public function __construct(
        public string $name,
        public ?string $domain,
        public ?string $status,
        public bool $deployed,
        public array $raw,
    ) {}

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            name: Value::string($row['name'] ?? null) ?? '',
            domain: Value::string($row['domain'] ?? null),
            status: Value::string($row['status'] ?? null),
            deployed: Value::bool($row['deployed'] ?? false),
            raw: $row,
        );
    }
}
