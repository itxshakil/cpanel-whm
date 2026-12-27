<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

/**
 * One line of an account's crontab, from cPanel API 2 Cron::listcron.
 */
final readonly class CronJob
{
    /**
     * @param  string  $key  identifies the line as long as it isn't edited
     * @param  int  $line  its position now; it changes when lines above it are removed
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $key,
        public int $line,
        public string $command,
        public string $minute,
        public string $hour,
        public string $day,
        public string $month,
        public string $weekday,
        public array $raw,
    ) {}

    /**
     * The five time fields, e.g. "0 3 * * *".
     */
    public function schedule(): string
    {
        return "{$this->minute} {$this->hour} {$this->day} {$this->month} {$this->weekday}";
    }

    /**
     * Null for a row that isn't a job: listcron ends with one that only counts.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): ?self
    {
        $key = Value::string($row['linekey'] ?? null);
        $command = Value::string($row['command'] ?? null);
        $line = Value::int($row['count'] ?? null);

        if ($key === null || $command === null || $line === null) {
            return null;
        }

        $field = static fn (string $name): string => Value::string($row[$name] ?? null) ?? '*';

        return new self($key, $line, $command, $field('minute'), $field('hour'), $field('day'), $field('month'), $field('weekday'), $row);
    }
}
