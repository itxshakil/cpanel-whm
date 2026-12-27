<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

use Carbon\CarbonImmutable;

/**
 * A file or folder in a cPanel account, from UAPI Fileman::list_files.
 */
final readonly class FileEntry
{
    /**
     * @param  string  $path  the full path on the server, e.g. /home/acme/public_html/index.html
     * @param  string  $type  file, dir, link, ...
     * @param  string|null  $permissions  octal, e.g. "0644"
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $type,
        public ?int $size,
        public ?CarbonImmutable $modifiedAt,
        public ?string $permissions,
        public array $raw,
    ) {}

    public function isDirectory(): bool
    {
        return $this->type === 'dir';
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $mode = Value::int($row['mode'] ?? null);

        return new self(
            // Not Value::string(): a file name may start or end with a space.
            name: is_scalar($row['file'] ?? null) ? (string) $row['file'] : '',
            path: is_scalar($row['fullpath'] ?? null) ? (string) $row['fullpath'] : '',
            type: Value::string($row['type'] ?? null) ?? 'file',
            size: Value::int($row['size'] ?? null),
            modifiedAt: Value::timestamp($row['mtime'] ?? null),
            permissions: $mode === null ? null : sprintf('%04o', $mode & 0o7777),
            raw: $row,
        );
    }
}
