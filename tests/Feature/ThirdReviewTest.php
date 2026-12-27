<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Events\WhmFunctionSucceeded;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class ThirdReviewTest extends TestCase
{
    private function useStore(string $store): void
    {
        // What a new Laravel 13 app ships with: no cached objects.
        config()->set('cache.serializable_classes', false);
        config()->set('cache.default', $store);

        if ($store === 'database') {
            config()->set('database.default', 'testing');
            config()->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
            config()->set('cache.stores.database', ['driver' => 'database', 'table' => 'cache', 'connection' => 'testing']);
            Schema::create('cache', static function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->bigInteger('expiration');
            });
        }

        if ($store === 'redis-like') {
            // Redis gives numbers back as strings. Not static: Laravel 12 binds the closure.
            Cache::extend('redis-like', fn (): Repository => new Repository(new class extends ArrayStore
            {
                public function get($key)
                {
                    $value = parent::get($key);

                    return is_int($value) ? (string) $value : $value;
                }
            }));
            config()->set('cache.stores.redis-like', ['driver' => 'redis-like']);
        }

        if ($store === 'file') {
            config()->set('cache.stores.file', ['driver' => 'file', 'path' => sys_get_temp_dir().'/cpanel-whm-'.bin2hex(random_bytes(6))]);
        }
    }

    #[Test]
    #[TestWith(['array'])]
    #[TestWith(['file'])]
    #[TestWith(['database'])]
    #[TestWith(['redis-like'])]
    public function a_cached_read_is_kept_until_something_changes(string $store): void
    {
        $this->useStore($store);
        $fake = Whm::fake([
            'listaccts' => ['acct' => [['user' => 'acme', 'suspended' => 0]]],
            'suspendacct' => Whm::response(),
            'uapi_cpanel' => Whm::uapi([]),
            'version' => ['version' => '1'],
        ]);

        self::assertSame('acme', Whm::cache(300)->accounts()->list()->firstOrFail()->username);
        self::assertSame('acme', Whm::cache(300)->accounts()->list()->firstOrFail()->username);
        $fake->assertCalledTimes('listaccts', 1);

        // Reads as an account, and a batch of reads, change nothing.
        Whm::asUser('acme')->email()->list();
        Whm::batch()->add('version')->send();
        Whm::cache(300)->accounts()->list();
        $fake->assertCalledTimes('listaccts', 1);

        foreach ([2, 3] as $times) {
            Whm::suspensions()->suspend('acme');
            Whm::cache(300)->accounts()->list();
            Whm::cache(300)->accounts()->list();
            $fake->assertCalledTimes('listaccts', $times);
        }

        Whm::flushCache();
        Whm::cache(300)->accounts()->list();
        $fake->assertCalledTimes('listaccts', 4);
    }

    #[Test]
    public function a_forwarder_has_its_address_and_destination_the_right_way_round(): void
    {
        Whm::fake(['uapi:Email::list_forwarders' => Whm::uapi([['dest' => 'info@acme.example', 'forward' => 'ops@example.com']])]);

        $forwarder = Whm::asUser('acme')->email()->forwarders('acme.example')->firstOrFail();

        self::assertSame(['info@acme.example', 'ops@example.com'], [$forwarder->address, $forwarder->destination]);
    }

    #[Test]
    public function a_reply_cut_short_may_have_reached_the_server(): void
    {
        Http::fake(['*' => static fn () => throw new ConnectionException('cURL error 18: transfer closed with 210 bytes remaining to read')]);

        try {
            Whm::call('createacct', ['username' => 'acme']);
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed $exception) {
            self::assertTrue($exception->mayHaveReachedServer());
        }
    }

    #[Test]
    public function a_certificate_error_points_to_the_certificate(): void
    {
        Http::fake(['*' => static fn () => throw new ConnectionException('cURL error 60: SSL certificate problem: self-signed certificate')]);

        try {
            Whm::server()->version();
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed $exception) {
            self::assertStringContainsString('WHM_CA_BUNDLE', $exception->hint());
        }
    }

    #[Test]
    public function a_created_account_hides_the_password_whm_repeats(): void
    {
        Whm::fake(['createacct' => Whm::response(['user' => 'acme'], metadata: ['output' => ['raw' => '| PassWord: s3cret-Pass |']])]);

        $account = Whm::accounts()->create(new NewAccount('acme', 'acme.example', password: 's3cret-Pass'));

        self::assertSame('s3cret-Pass', $account->password);
        self::assertStringNotContainsString('s3cret-Pass', print_r($account, true));
    }

    #[Test]
    public function plain_reads_work_on_a_read_only_connection_and_fire_no_event(): void
    {
        config()->set('cpanel-whm.connections.main.read_only', true);
        Event::fake([WhmFunctionSucceeded::class]);
        Whm::fake(['uapi_cpanel' => Whm::uapi([]), 'cpanel' => Whm::response(['cpanelresult' => ['data' => [], 'event' => ['result' => 1]]]), '*' => Whm::response()]);

        Whm::backups()->dates();
        Whm::backups()->users('2026-10-02');
        Whm::asUser('acme')->webApps()->find('shop');
        Whm::asUser('acme')->webApps()->logs('shop');
        Whm::asUser('acme')->cron()->list();

        Event::assertNotDispatched(WhmFunctionSucceeded::class);
    }

    #[Test]
    public function a_refused_login_says_which_port_it_needs(): void
    {
        Http::fake(['*' => Http::response(Responses::envelope(['url' => 'https://server.example.com:8443/cpsess1/login/', 'cp_security_token' => '/cpsess1']))]);

        try {
            Whm::asUser('acme')->session()->uapi('Email', 'list_pops');
            self::fail('Expected WhmHttpError');
        } catch (WhmHttpError $exception) {
            self::assertStringContainsString('2083', (string) $exception->hint());
        }
    }

    #[Test]
    public function a_threshold_that_is_not_a_number_is_an_error(): void
    {
        Whm::fake()->allowStrayCalls();

        $this->artisan('whm:usage', ['--threshold' => 'abc'])->assertFailed()->expectsOutputToContain('threshold');
    }
}
