<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

use Carbon\CarbonImmutable;

/**
 * A backup of one account, from UAPI Backup::list_backups. cPanel documents a
 * list of dates; some versions send file names or objects instead.
 */
final readonly class AccountBackup
{
    /**
     * @param  string  $date  YYYY-MM-DD
     * @param  CarbonImmutable|null  $createdAt  when it was made, or null when cPanel gave only the day.
     *                                           A file name's time is the server's local time, read in $timezone.
     * @param  string|null  $file  the backup's file name, when cPanel gave one
     * @param  mixed  $raw  the entry as cPanel sent it
     */
    public function __construct(
        public string $date,
        public ?CarbonImmutable $createdAt = null,
        public ?string $file = null,
        public mixed $raw = null,
    ) {}

    /**
     * Null for an entry that names no date.
     *
     * @param  string|null  $timezone  the server's timezone; UTC when null
     */
    public static function fromEntry(mixed $entry, ?string $timezone = null): ?self
    {
        $timezone ??= 'UTC';
        $file = null;

        if (is_array($entry)) {
            $file = Value::string($entry['file'] ?? $entry['name'] ?? null);
            $modified = Value::timestamp($entry['mtime'] ?? null)?->setTimezone($timezone);

            if ($modified instanceof CarbonImmutable) {
                return new self($modified->format('Y-m-d'), $modified, $file, $entry);
            }
        }

        $text = $file ?? Value::string(is_array($entry) ? $entry['date'] ?? null : $entry);

        if ($text === null) {
            return null;
        }

        // backup-MM.DD.YYYY_HH-mm-ss_user.tar.gz
        if (preg_match('/backup-(\d{1,2})\.(\d{1,2})\.(\d{4})_(\d{1,2})-(\d{1,2})-(\d{1,2})_/', $text, $match) === 1) {
            [$month, $day, $year, $hour, $minute, $second] = array_map(intval(...), array_slice($match, 1));

            if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
                return null;
            }

            $made = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, $timezone);

            return $made instanceof CarbonImmutable ? new self($made->format('Y-m-d'), $made, basename($text), $entry) : null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', $text, $match) !== 1 || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        $date = "{$match[1]}-{$match[2]}-{$match[3]}";

        // Midnight UTC is how cPanel writes a day without a time.
        if (preg_match('/T(\d{2}:\d{2}:\d{2})(?:\.\d+)?Z$/D', $text, $time) === 1 && $time[1] !== '00:00:00' && strtotime($time[1]) !== false) {
            $made = CarbonImmutable::parse("{$date} {$time[1]}", 'UTC')->setTimezone($timezone);

            return new self($made->format('Y-m-d'), $made, $file, $entry);
        }

        return new self($date, null, $file, $entry);
    }
}
