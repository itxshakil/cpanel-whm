<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature\Modules;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\HostedDomain;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Enums\UapiFailure;
use Itxshakil\CpanelWhm\Events\AccountCreated;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use Itxshakil\CpanelWhm\WhmRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class OneDotOneTest extends TestCase
{
    #[Test]
    #[TestWith([502, 'Bad gateway'])]
    #[TestWith([200, '{"metadata":{"resu'])]
    public function create_or_recover_finds_the_account_after_an_unreadable_answer(int $status, string $body): void
    {
        Event::fake([AccountCreated::class]);
        Whm::fake(['createacct' => Whm::httpError($status, $body), 'accountsummary' => $this->summary(Carbon::now()->getTimestamp())]);

        $account = Whm::accounts()->createOrRecover($this->newAccount());

        self::assertTrue($account->recovered);
        Event::assertDispatched(AccountCreated::class);
    }

    #[Test]
    public function create_or_recover_never_takes_an_account_that_was_there_before(): void
    {
        $old = $this->summary(Carbon::now()->subHour()->getTimestamp());

        foreach ([Whm::httpError(502), Whm::timedOutAfterSending()] as $answer) {
            Event::fake([AccountCreated::class]);
            Whm::fake(['createacct' => $answer, 'accountsummary' => $old]);

            try {
                Whm::accounts()->createOrRecover($this->newAccount());
                self::fail('Expected the original error.');
            } catch (WhmHttpError|WhmConnectionFailed) {
                Event::assertNotDispatched(AccountCreated::class);
            }
        }
    }

    #[Test]
    public function after_an_http_error_an_account_without_a_creation_date_is_not_taken(): void
    {
        Whm::fake(['createacct' => Whm::httpError(502), 'accountsummary' => Whm::response(['acct' => [['user' => 'acme', 'domain' => 'acme.example']]])]);

        $this->expectException(WhmHttpError::class);

        Whm::accounts()->createOrRecover($this->newAccount());
    }

    #[Test]
    #[TestWith([400])]
    #[TestWith([401])]
    #[TestWith([403])]
    public function create_or_recover_does_not_look_when_whm_refused_the_request(int $status): void
    {
        $fake = Whm::fake(['createacct' => Whm::httpError($status)]);

        try {
            Whm::accounts()->createOrRecover($this->newAccount());
            self::fail('Expected WhmHttpError');
        } catch (WhmHttpError) {
            $fake->assertNotCalled('accountsummary');
        }
    }

    #[Test]
    public function a_failed_lookup_does_not_hide_that_whm_may_have_made_the_account(): void
    {
        Whm::fake(['createacct' => Whm::timedOutAfterSending(), 'accountsummary' => Whm::connectionError('cURL error 7: Failed to connect')]);

        try {
            Whm::accounts()->createOrRecover($this->newAccount());
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed $whmConnectionFailed) {
            self::assertTrue($whmConnectionFailed->mayHaveReachedServer());
        }
    }

    #[Test]
    public function create_or_recover_takes_a_timeout(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        Whm::accounts()->createOrRecover($this->newAccount(), 45);

        $fake->assertCalled('createacct', static fn (array $params, WhmRequest $request): bool => $request->timeout === 45);
    }

    #[Test]
    public function staging_an_app_takes_a_timeout_and_keeps_its_default(): void
    {
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi(['name' => 'shop'])]);
        $apps = Whm::asUser('acme')->webApps();

        $apps->stageFromArchive('shop', 'shop.zip');
        $apps->stageFromArchive('shop', 'shop.zip', timeout: 60);
        $apps->stageFromGit('shop', 'https://github.com/acme/shop.git', timeout: 90);

        self::assertSame([300, 60, 90], array_map(static fn (WhmRequest $request): ?int => $request->timeout, $fake->recorded('uapi_cpanel')));
    }

    #[Test]
    public function staging_refuses_a_timeout_below_one_second(): void
    {
        $fake = Whm::fake();

        try {
            Whm::asUser('acme')->webApps()->stageFromArchive('shop', 'shop.zip', timeout: 0);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $fake->assertNothingSent();
        }
    }

    #[Test]
    public function deploying_an_app_takes_a_timeout(): void
    {
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi()])->allowStrayCalls();
        $apps = Whm::asUser('acme')->webApps();

        $apps->deploy('shop', 15);
        $apps->redeploy('shop', timeout: 20);
        $apps->deploy('shop');

        self::assertSame([15, 20, null], array_map(static fn (WhmRequest $request): ?int => $request->timeout, $fake->recorded('uapi_cpanel')));
    }

    #[Test]
    #[TestWith(['The directory “/home/acme/x” does not exist.', UapiFailure::Missing])]
    #[TestWith(['No such file or directory', UapiFailure::Missing])]
    #[TestWith(['The subdomain “shop.acme.example” already exists.', UapiFailure::AlreadyExists])]
    #[TestWith(['You do not have the feature “webapps”.', UapiFailure::FeatureDisabled])]
    #[TestWith(['You have exceeded the maximum allowed subdomains: 5', UapiFailure::LimitReached])]
    #[TestWith(['You have reached the maximum number of applications.', UapiFailure::LimitReached])]
    #[TestWith(['The function “nope” does not exist in the module “Email”.', UapiFailure::Unknown])]
    #[TestWith(['Something else went wrong.', UapiFailure::Unknown])]
    public function a_failed_uapi_call_says_what_kind_of_failure_it_is(string $error, UapiFailure $expected): void
    {
        self::assertSame($expected, (new UapiCallFailed('Email', 'x', new UapiResult(false, null, [$error])))->failure());
    }

    #[Test]
    public function every_domain_of_an_account_is_listed_with_its_folder(): void
    {
        $row = static fn (string $domain, string $type, string $root): array => ['domain' => $domain, 'type' => $type, 'documentroot' => $root, 'homedir' => '/home2/acme', 'phpversion' => 'ea-php84'];

        Whm::fake(['uapi_cpanel' => Whm::uapi([
            'main_domain' => $row('acme.example', 'main_domain', '/home2/acme/public_html'),
            'addon_domains' => [$row('Shop.example', 'addon_domain', '/home2/acme/shop')],
            'sub_domains' => [$row('blog.acme.example', 'sub_domain', '/home2/acme/public_html/blog'), $row('old.acme.example', 'sub_domain', '/var/www/old')],
            'parked_domains' => ['acme.net'],
        ])]);

        $domains = Whm::asUser('acme')->domains()->all()->keyBy(static fn (HostedDomain $domain): string => $domain->domain);

        self::assertSame(['acme.example', 'shop.example', 'blog.acme.example', 'old.acme.example', 'acme.net'], $domains->keys()->all());
        self::assertSame(['main', 'addon', 'sub', 'sub', 'parked'], $domains->pluck('type')->all());
        self::assertSame(['public_html', 'shop', 'public_html/blog', null, 'public_html'], $domains->map(static fn (HostedDomain $domain): ?string => $domain->folder())->values()->all());
        self::assertTrue($domains['acme.net']->isAlias());
        self::assertSame('ea-php84', $domains['shop.example']->phpVersion);
    }

    #[Test]
    public function a_folder_is_only_known_inside_the_home_directory(): void
    {
        $domain = static fn (?string $root, ?string $home): HostedDomain => new HostedDomain('a.example', 'sub', $root, $home, null, null);

        self::assertSame('', $domain('/home/acme', '/home/acme')->folder());
        self::assertNull($domain('/home/acme2/site', '/home/acme')->folder());
        self::assertNull($domain('/home/acme/site', null)->folder());
        self::assertNull($domain(null, '/home/acme')->folder());
    }

    #[Test]
    public function an_answer_without_domains_is_an_empty_list(): void
    {
        Whm::fake(['uapi_cpanel' => Whm::uapi(['addon_domains' => [], 'main_domain' => null])]);

        self::assertTrue(Whm::asUser('acme')->domains()->all()->isEmpty());
    }

    private function newAccount(): NewAccount
    {
        return new NewAccount(username: 'acme', domain: 'acme.example');
    }

    private function summary(int $createdAt): mixed
    {
        return Whm::response(['acct' => [Responses::account(['user' => 'acme', 'domain' => 'acme.example', 'unix_startdate' => $createdAt])]]);
    }
}
