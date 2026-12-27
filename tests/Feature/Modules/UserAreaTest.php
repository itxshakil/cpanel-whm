<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature\Modules;

use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\AccountBackup;
use Itxshakil\CpanelWhm\Data\CronJob;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\TestCase;
use Itxshakil\CpanelWhm\WhmRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class UserAreaTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private static function api2(array $rows): mixed
    {
        return Whm::response(['cpanelresult' => ['data' => $rows, 'event' => ['result' => 1]]]);
    }

    #[Test]
    public function files_are_listed_read_and_written(): void
    {
        $fake = Whm::fake([
            'uapi:Fileman::list_files' => Whm::uapi([['file' => 'index.html', 'fullpath' => '/home/acme/public_html/index.html', 'type' => 'file', 'size' => '12', 'mtime' => 1_400_573_272, 'mode' => '33188']]),
            'uapi:Fileman::get_file_content' => Whm::uapi(['content' => '<h1>Hi</h1>']),
            'uapi:Fileman::save_file_content' => Whm::uapi([]),
        ]);
        $files = Whm::asUser('acme')->files();

        $file = $files->list('public_html')->firstOrFail();
        self::assertSame(['index.html', 12, '0644', false], [$file->name, $file->size, $file->permissions, $file->isDirectory()]);
        self::assertSame('<h1>Hi</h1>', $files->read('public_html/index.html'));
        $files->write('/home/acme/.htaccess', 'Options -Indexes');

        $fake->assertUapiCalled('acme', 'Fileman', 'get_file_content', static fn (array $p): bool => $p['dir'] === 'public_html' && $p['file'] === 'index.html');
        $fake->assertUapiCalled('acme', 'Fileman', 'save_file_content', static fn (array $p): bool => $p['dir'] === '/home/acme' && $p['file'] === '.htaccess' && $p['fallback'] === 0);
    }

    #[Test]
    public function an_upload_can_be_asserted_on_the_fake(): void
    {
        $fake = Whm::fake(['uapi:Fileman::upload_files' => Whm::uapi(['uploads' => [['status' => 1]]])]);

        Whm::asUser('acme')->files()->upload(Upload::fromContents('x', 'site.zip'), 'public_html');

        $fake->assertUapiCalled('acme', 'Fileman', 'upload_files', static fn (array $p): bool => $p['file-0'] instanceof Upload && $p['file-0']->name() === 'site.zip');
        $fake->assertNotCalled('create_user_session');
    }

    #[Test]
    #[DataProvider('refusedUploads')]
    public function a_refused_upload_throws_with_the_reason(mixed $data, string $reason): void
    {
        Whm::fake(['uapi:Fileman::upload_files' => Whm::uapi($data)]);

        $this->expectException(UapiCallFailed::class);
        $this->expectExceptionMessageMatches("/{$reason}/");

        Whm::asUser('acme')->files()->upload(Upload::fromContents('x', 'site.zip'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedUploads(): iterable
    {
        yield 'full disk' => [['uploads' => [['status' => 0, 'reason' => 'Disk quota exceeded']]], 'Disk quota exceeded'];
        yield 'no answer' => [[], 'did not say'];
    }

    #[Test]
    public function an_archive_is_unpacked_with_full_paths_in_the_real_home_directory(): void
    {
        $fake = Whm::fake([
            'uapi:Variables::get_user_information' => Whm::uapi(['home' => '/home2/acme']),
            'cpanel' => self::api2([['result' => 1]]),
        ]);

        Whm::asUser('acme')->files()->extract('site.zip', 'public_html');
        Whm::asUser('acme')->files()->trash('public_html/old', '/home2/acme/tmp/x');

        $fake->assertCalled('cpanel', static fn (array $p): bool => $p['op'] === 'extract' && $p['sourcefiles'] === '/home2/acme/site.zip' && $p['destfiles'] === '/home2/acme/public_html');
        $fake->assertCalled('cpanel', static fn (array $p): bool => $p['op'] === 'trash' && $p['sourcefiles'] === '/home2/acme/public_html/old,/home2/acme/tmp/x' && ! isset($p['destfiles']));
    }

    #[Test]
    public function one_failed_file_operation_is_reported(): void
    {
        Whm::fake(['cpanel' => self::api2([['result' => 1], ['result' => 0, 'err' => 'No such file']])]);

        $this->expectException(UapiCallFailed::class);
        $this->expectExceptionMessageMatches('/No such file/');

        Whm::asUser('acme')->files()->trash('/home/acme/a', '/home/acme/b');
    }

    #[Test]
    #[DataProvider('dangerousPaths')]
    public function a_path_that_names_nothing_is_never_deleted(string $path): void
    {
        $fake = Whm::fake()->allowStrayCalls();

        foreach (['delete', 'trash'] as $method) {
            try {
                Whm::asUser('acme')->files()->{$method}($path);
                self::fail("Expected {$method} to refuse [{$path}]");
            } catch (InvalidArgumentException) {
                $fake->assertNothingSent();
            }
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function dangerousPaths(): iterable
    {
        yield [''];
        yield ['/'];
        yield ['.'];
        yield ['public_html/..'];
    }

    #[Test]
    public function an_addon_domain_is_removed_by_its_key(): void
    {
        $fake = Whm::fake([
            'uapi:AddonDomain::listaddondomains' => Whm::uapi([['domain' => 'addon.example', 'domainkey' => 'addon_acme.example', 'fullsubdomain' => 'addon.acme.example', 'dir' => '/home/acme/addon']]),
            'uapi:AddonDomain::deladdondomain' => Whm::uapi(),
            'uapi:Park::listparkeddomains' => Whm::uapi([['domain' => 'alias.example', 'dir' => '/home/acme/public_html']]),
        ]);
        $domains = Whm::asUser('acme')->domains();

        self::assertFalse($domains->aliases()->firstOrFail()->isAddon());
        $domains->removeAddon('ADDON.example');
        $fake->assertUapiCalled('acme', 'AddonDomain', 'deladdondomain', static fn (array $p): bool => $p['subdomain'] === 'addon_acme.example');

        $this->expectException(InvalidArgumentException::class);
        $domains->removeAddon('other.example');
    }

    #[Test]
    public function a_cron_job_is_removed_by_its_current_line(): void
    {
        $row = static fn (string $key, int $line): array => ['linekey' => $key, 'count' => $line, 'command' => "run {$key}", 'minute' => '0', 'hour' => '3', 'day' => '*', 'month' => '*', 'weekday' => '*'];
        $lists = Whm::sequence(self::api2([$row('a', 1), $row('b', 2), ['count' => 3]]), self::api2([$row('b', 1), ['count' => 2]]), self::api2([['count' => 1]]));
        $fake = Whm::fake(['cpanel' => static fn (WhmRequest $request): mixed => $request->params['cpanel_jsonapi_func'] === 'listcron' ? $lists : self::api2([['status' => 1]])]);
        $cron = Whm::asUser('acme')->cron();

        $jobs = $cron->list();
        self::assertCount(2, $jobs);
        $job = $jobs->last();
        self::assertInstanceOf(CronJob::class, $job);
        self::assertSame('0 3 * * *', $job->schedule());

        self::assertTrue($cron->remove($job));
        $fake->assertCalled('cpanel', static fn (array $p): bool => $p['cpanel_jsonapi_func'] === 'remove_line' && $p['line'] === 1);
        self::assertFalse($cron->remove($job));
    }

    #[Test]
    #[DataProvider('badCronLines')]
    public function a_cron_line_is_checked_before_it_is_sent(string $schedule, string $command): void
    {
        $fake = Whm::fake()->allowStrayCalls();

        try {
            Whm::asUser('acme')->cron()->add($schedule, $command);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $fake->assertNothingSent();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badCronLines(): iterable
    {
        yield 'four fields' => ['0 3 * *', 'run'];
        yield 'second line' => ['0 3 * * *', "run\n* * * * * evil"];
        yield 'empty' => ['0 3 * * *', ' '];
    }

    #[Test]
    public function ftp_logins_are_split_and_unlimited_is_null(): void
    {
        $fake = Whm::fake([
            'uapi:Ftp::list_ftp_with_disk' => Whm::uapi([['serverlogin' => 'deploy@acme.example', 'dir' => '/home/acme/x', 'accttype' => 'sub', '_diskused' => '2.34', '_diskquota' => 'unlimited']]),
            'uapi:Ftp::add_ftp' => Whm::uapi(),
            'uapi:Ftp::delete_ftp' => Whm::uapi(),
        ]);
        $ftp = Whm::asUser('acme')->ftp();

        self::assertNull($ftp->list()->firstOrFail()->quotaMegabytes);
        $ftp->create('deploy@acme.example', 's3cret-Pass', 'public_html');
        $ftp->delete('deploy@acme.example');

        $fake->assertUapiCalled('acme', 'Ftp', 'add_ftp', static fn (array $p): bool => $p['user'] === 'deploy' && $p['domain'] === 'acme.example' && $p['quota'] === 0);
        $fake->assertUapiCalled('acme', 'Ftp', 'delete_ftp', static fn (array $p): bool => $p['destroy'] === 0);
    }

    #[Test]
    public function a_web_app_is_staged_configured_and_deployed(): void
    {
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi(['name' => 'shop-2', 'domain' => 'shop-2.acme.example', 'deployed' => false, 'status' => 'staged'])]);
        $apps = Whm::asUser('acme')->webApps();

        $app = $apps->stageFromArchive('shop', 'site.zip');
        $apps->configure($app->name, ['startup_command' => 'npm start', 'name' => 'ignored']);
        $apps->deploy($app->name);

        self::assertSame('shop-2', $app->name);
        $fake->assertUapiCalled('acme', 'WebApp', 'configure', static fn (array $p): bool => $p['name'] === 'shop-2');
        $fake->assertUapiCalled('acme', 'WebApp', 'deploy');
    }

    #[Test]
    public function a_backup_goes_over_scp_without_an_empty_passphrase(): void
    {
        $fake = Whm::fake(['uapi:Backup::fullbackup_to_scp_with_key' => Whm::uapi(['pid' => '2857'])]);

        self::assertSame('2857', Whm::asUser('acme')->backups()->toScp('backup.example', 'nightly', directory: '/backups'));
        $fake->assertUapiCalled('acme', 'Backup', 'fullbackup_to_scp_with_key', static fn (array $p): bool => $p === ['host' => 'backup.example', 'key_name' => 'nightly', 'directory' => '/backups']);
    }

    #[Test]
    #[DataProvider('backupEntries')]
    public function every_shape_of_backup_entry_is_read(mixed $entry, ?string $date, ?string $createdAt): void
    {
        $backup = AccountBackup::fromEntry($entry, 'America/Toronto');

        self::assertSame($date, $backup?->date);
        self::assertSame($createdAt, $backup?->createdAt?->utc()->format('Y-m-d H:i'));
    }

    /**
     * @return iterable<string, array{mixed, string|null, string|null}>
     */
    public static function backupEntries(): iterable
    {
        yield 'documented' => ['2014-12-02T00:00:00.000Z', '2014-12-02', null];
        yield 'day' => ['2026-10-02', '2026-10-02', null];
        yield 'file name' => ['backup-10.17.2026_23-30-15_acme.tar.gz', '2026-10-17', '2026-10-18 03:30'];
        yield 'object' => [['file' => 'backup-1.tar.gz', 'mtime' => 1_790_000_000], '2026-09-21', '2026-09-21 14:13'];
        yield 'impossible date' => ['2026-13-45', null, null];
        yield 'text' => ['weekly', null, null];
        yield 'nothing' => [null, null, null];
    }
}
