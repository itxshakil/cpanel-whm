<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * One line of an account's resource use, from UAPI ResourceUsage::get_usages:
 * disk, databases, mailboxes and, on CloudLinux, CPU and memory.
 */
final readonly class ResourceUsage
{
    /**
     * @param  float|null  $maximum  null when there is no limit
     * @param  string|null  $error  why cPanel couldn't read it
     * @param  string|null  $unit  cPanel's formatter: format_bytes, format_bytes_per_second, percent, or null for a count
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public string $description,
        public ?float $used,
        public ?float $maximum,
        public ?string $error,
        public ?string $unit,
        public array $raw,
    ) {}

    /**
     * Use as a share of the limit, or null without a limit or a value.
     */
    public function percent(): ?float
    {
        return $this->used === null || $this->maximum === null || $this->maximum <= 0.0
            ? null
            : round($this->used / $this->maximum * 100, 1);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id: Value::string($row['id'] ?? null) ?? '',
            description: Value::string($row['description'] ?? null) ?? '',
            used: is_numeric($row['usage'] ?? null) ? (float) $row['usage'] : null,
            maximum: is_numeric($row['maximum'] ?? null) ? (float) $row['maximum'] : null,
            // cPanel documents a string or null; some servers send 0 or false for "none".
            error: is_string($row['error'] ?? null) ? Value::string($row['error']) : null,
            unit: Value::string($row['formatter'] ?? null),
            raw: $row,
        );
    }
}
