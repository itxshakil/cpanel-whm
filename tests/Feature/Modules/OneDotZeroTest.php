<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature\Modules;

use DateTimeImmutable;
use Illuminate\Support\Facades\Event;
use Itxshakil\CpanelWhm\Data\Account;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Events\AccountModified;
use Itxshakil\CpanelWhm\Events\WhmRequestSending;
use Itxshakil\CpanelWhm\Exceptions\AccountChangeRefused;
use Itxshakil\CpanelWhm\Exceptions\AccountNotFound;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Queue\FailWhenMisconfigured;
use Itxshakil\CpanelWhm\Support\UsernameRules;
use Itxshakil\CpanelWhm\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

final class OneDotZeroTest extends TestCase
{
    #[Test]
    #[TestWith(['You cannot create a session for the user "liam5y4k" because they do not exist.'])]
    #[TestWith(['liam5y4k is not a valid username on this system.'])]
    public function a_missing_account_is_recognised_however_whm_words_it(string $reason): void
    {
        Whm::fake(['create_user_session' => Whm::failure($reason)]);

        $this->expectException(AccountNotFound::class);

        Whm::sessions()->create('liam5y4k');
    }

    #[Test]
    public function a_change_refused_in_a_warning_is_an_error_and_fires_no_event(): void
    {
        Event::fake([AccountModified::class]);
        Whm::fake(['modifyacct' => Whm::response([], metadata: ['output' => ['warnings' => ['You cannot change backup settings.']]])]);

        try {
            Whm::accounts()->modify('acme', ['BACKUP' => 1]);
            self::fail('Expected AccountChangeRefused');
        } catch (AccountChangeRefused $exception) {
            self::assertSame('You cannot change backup settings.', $exception->reason());
            Event::assertNotDispatched(AccountModified::class);
        }
    }

    #[Test]
    public function other_warnings_are_left_to_the_caller(): void
    {
        Event::fake([AccountModified::class]);
        Whm::fake(['modifyacct' => Whm::response([], metadata: ['output' => ['warnings' => ['The shell was changed; the user must sign in again.']]])]);

        self::assertCount(1, Whm::accounts()->modify('acme', ['HASSHELL' => 1])->warnings());
        Event::assertDispatched(AccountModified::class);
    }

    #[Test]
    public function an_account_has_a_uid_and_a_numeric_disk_limit(): void
    {
        $limited = Account::fromArray(['user' => 'acme', 'uid' => '1001', 'disklimit' => '500M']);
        $unlimited = Account::fromArray(['user' => 'acme', 'disklimit' => 'unlimited']);

        self::assertSame([1001, 500, false], [$limited->uid, $limited->diskLimitMegabytes(), $limited->hasUnlimitedDisk()]);
        self::assertSame([null, null, true], [$unlimited->uid, $unlimited->diskLimitMegabytes(), $unlimited->hasUnlimitedDisk()]);
    }

    #[Test]
    public function mail_stats_leave_out_the_server_and_sort_by_failures(): void
    {
        $fake = Whm::fake(['emailtrack_user_stats' => ['records' => [
            ['USER' => '-remote-', 'SENDCOUNT' => 900],
            ['USER' => 'calm', 'SENDCOUNT' => 5, 'FAILCOUNT' => 0],
            ['USER' => 'spammy', 'PRIMARY_DOMAIN' => 'spam.example', 'SENDCOUNT' => '400', 'FAILCOUNT' => '390', 'REACHED_MAXEMAILS' => 1],
        ]]]);

        $stats = Whm::usage()->mail(new DateTimeImmutable('@1700000000'), new DateTimeImmutable('@1700086400'));

        self::assertSame(['spammy', 'calm'], $stats->pluck('user')->all());
        self::assertTrue($stats->firstOrFail()->reachedHourlyLimit);
        $fake->assertCalled('emailtrack_user_stats', static fn (array $p): bool => $p === ['starttime' => 1_700_000_000, 'endtime' => 1_700_086_400]);
    }

    #[Test]
    #[TestWith(['Zoë.Smith@example.com', 'zoesmith'])]
    #[TestWith(['bakery-shop.example', 'bakerysh'])]
    #[TestWith(['www.bakery.example', 'bakery'])]
    #[TestWith(['123john@example.com', 'u123john'])]
    #[TestWith(['test@example.com', 'utest'])]
    public function a_username_is_suggested_from_an_address(string $from, string $expected): void
    {
        Whm::fake(['verify_new_username' => Whm::response()]);

        self::assertSame($expected, Whm::accounts()->suggestUsername($from));
    }

    #[Test]
    public function a_taken_name_gets_a_random_ending(): void
    {
        Whm::fake(['verify_new_username' => Whm::sequence(Whm::failure('taken'), Whm::response())]);

        $name = Whm::accounts()->suggestUsername('johnsmith@example.com', static fn (string $name): bool => false);

        self::assertNotSame('johnsmit', $name);
        self::assertStringStartsWith('john', $name);
        self::assertTrue(UsernameRules::passes($name));
    }

    #[Test]
    public function an_address_without_letters_still_gets_a_name(): void
    {
        Whm::fake(['verify_new_username' => Whm::response()]);

        self::assertTrue(UsernameRules::passes(Whm::accounts()->suggestUsername('___@example.com')));
    }

    #[Test]
    public function it_gives_up_when_every_name_is_taken(): void
    {
        Whm::fake(['verify_new_username' => Whm::response()]);

        $this->expectException(RuntimeException::class);

        Whm::accounts()->suggestUsername('acme', static fn (): bool => true);
    }

    #[Test]
    public function resource_use_is_a_share_of_the_limit(): void
    {
        Whm::fake(['uapi:ResourceUsage::get_usages' => Whm::uapi([
            ['id' => 'lvecpu', 'description' => 'CPU', 'usage' => 25, 'maximum' => 100, 'error' => null],
            ['id' => 'mysql_databases', 'description' => 'Databases', 'usage' => 2, 'maximum' => null, 'error' => 0],
        ])]);

        $usage = Whm::asUser('acme')->resourceUsage();

        self::assertSame(25.0, $usage->firstOrFail()->percent());
        self::assertNull($usage->last()?->percent());
        self::assertNull($usage->last()?->error);
    }

    #[Test]
    public function a_job_with_wrong_settings_fails_at_once(): void
    {
        $job = new class
        {
            public ?Throwable $failedWith = null;

            public function fail(Throwable $exception): void
            {
                $this->failedWith = $exception;
            }
        };

        (new FailWhenMisconfigured)->handle($job, static fn () => Whm::connection('missing'));

        self::assertInstanceOf(InvalidConfiguration::class, $job->failedWith);
        self::assertSame('done', (new FailWhenMisconfigured)->handle($job, static fn (): string => 'done'));
    }

    #[Test]
    public function an_upload_never_shows_its_contents(): void
    {
        $upload = Upload::fromContents('PRIVATE', 'key.pem');
        Whm::fake()->allowStrayCalls();
        $seen = null;
        Event::listen(WhmRequestSending::class, static function (WhmRequestSending $event) use (&$seen): void {
            $seen = serialize($event);
        });

        Whm::call('restore_config_from_upload', ['file' => $upload]);

        self::assertStringNotContainsString('PRIVATE', (string) $seen);
        self::assertStringContainsString('[FILE key.pem]', (string) $seen);
        self::assertStringNotContainsString('PRIVATE', print_r($upload, true));

        $this->expectException(LogicException::class);
        serialize($upload);
    }
}
