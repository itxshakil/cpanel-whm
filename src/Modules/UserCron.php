<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\CronJob;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;

/**
 * Cron jobs of one account: Whm::asUser('acme')->cron()->add('0 3 * * *', 'php ~/backup.php').
 *
 * UAPI has no cron functions, so this uses cPanel API 2, which cPanel has
 * deprecated without a replacement.
 */
class UserCron extends UserModule
{
    /**
     * @return Collection<int, CronJob>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function list(): Collection
    {
        return collect(self::rows($this->user->api2('Cron', 'listcron')->data))->map(CronJob::fromArray(...))->filter()->values();
    }

    /**
     * @param  string  $schedule  five fields: minute, hour, day, month, weekday
     * @return string the new job's key, for update() and delete()
     *
     * @throws InvalidArgumentException when the schedule or command isn't one crontab line
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function add(string $schedule, string $command): ?string
    {
        return self::check('add_line', $this->user->api2('Cron', 'add_line', self::line($schedule, $command)));
    }

    /**
     * @param  CronJob|string  $job  the job or its key
     * @return string the job's new key: changing a job changes it
     *
     * @throws InvalidArgumentException when the schedule or command isn't one crontab line
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function update(CronJob|string $job, string $schedule, string $command): ?string
    {
        return self::check('edit_line', $this->user->api2('Cron', 'edit_line', ['linekey' => self::key($job), ...self::line($schedule, $command)]));
    }

    /**
     * Delete a job. cPanel deletes by line number, so the job is looked up again
     * first: its number may have changed since it was listed. Returns false when
     * it was gone already.
     *
     * @param  CronJob|string  $job  the job or its key
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function delete(CronJob|string $job): bool
    {
        $key = self::key($job);
        $current = $this->list()->first(static fn (CronJob $listed): bool => $listed->key === $key);

        if (! $current instanceof CronJob) {
            return false;
        }

        self::check('remove_line', $this->user->api2('Cron', 'remove_line', ['line' => $current->line]));

        return true;
    }

    private static function key(CronJob|string $job): string
    {
        return $job instanceof CronJob ? $job->key : $job;
    }

    /**
     * @return array<string, string>
     */
    private static function line(string $schedule, string $command): array
    {
        $fields = preg_split('/\s+/', trim($schedule)) ?: [];

        if (count($fields) !== 5) {
            throw new InvalidArgumentException("A cron schedule has five fields, e.g. \"0 3 * * *\"; got \"{$schedule}\".");
        }

        // A line break would add a second line to the crontab.
        if (trim($command) === '' || preg_match('/[\r\n\0]/', $command) === 1) {
            throw new InvalidArgumentException('A cron command must be one line and not empty.');
        }

        return [...array_combine(['minute', 'hour', 'day', 'month', 'weekday'], $fields), 'command' => $command];
    }

    /**
     * The changed line's key, when cPanel gave one.
     *
     * @throws UapiCallFailed
     */
    private static function check(string $function, UapiResult $result): ?string
    {
        $rows = self::rows($result->data);

        if (! Value::bool($rows[0]['status'] ?? false)) {
            throw new UapiCallFailed('Cron', $function, new UapiResult(false, $rows, [Value::string($rows[0]['statusmsg'] ?? null) ?? 'cPanel did not say whether the crontab was changed.']));
        }

        return Value::string($rows[0]['linekey'] ?? null);
    }
}
