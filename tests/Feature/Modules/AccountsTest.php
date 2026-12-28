<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature\Modules;

use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\Account;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Enums\SearchType;
use Itxshakil\CpanelWhm\Events\AccountCreated;
use Itxshakil\CpanelWhm\Events\AccountRemoved;
use Itxshakil\CpanelWhm\Exceptions\AccountNotFound;
use Itxshakil\CpanelWhm\Exceptions\InvalidUsername;
use Itxshakil\CpanelWhm\Exceptions\WhmCommandFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmPermissionDenied;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Modules\Accounts;
use Itxshakil\CpanelWhm\Support\Filter;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use Itxshakil\CpanelWhm\WhmRequest;
use Itxshakil\CpanelWhm\WhmResponse;
use PHPUnit\Framework\Attributes\Test;

final class AccountsTest extends TestCase
{
    #[Test]
    public function create_posts_with_a_long_timeout_and_returns_what_whm_assigned(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(
            ['user' => 'acme1', 'ip' => '203.0.113.20', 'package' => 'starter', 'nameserver' => 'ns1.example.com', 'nameserver2' => 'ns2.example.com'],
            'Account Creation Ok',
            ['output' => ['raw' => 'Account Creation Complete!!!']],
        )]);

        $account = Whm::accounts()->create(new NewAccount(
            username: 'Acme',
            domain: 'Acme.Example',
            package: 'starter',
            password: 'S3cure!pass',
            contactEmail: 'ops@acme.example',
        ));

        self::assertSame('acme1', $account->username);
        self::assertSame('acme.example', $account->domain);
        self::assertSame('203.0.113.20', $account->ip);
        self::assertSame(['ns1.example.com', 'ns2.example.com'], $account->nameservers);
        self::assertSame('Account Creation Complete!!!', $account->rawOutput);

        $fake->assertCalled('createacct', static fn (array $params, WhmRequest $request): bool => $request->method === HttpMethod::Post
            && $request->timeout === 120
            && $params === [
                'username' => 'acme',
                'domain' => 'acme.example',
                'plan' => 'starter',
                'password' => 'S3cure!pass',
                'contactemail' => 'ops@acme.example',
            ]);
    }

    #[Test]
    public function an_account_sent_as_given_skips_local_rules_normalisation_and_password_generation(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'test-Acme'])]);

        // "test-Acme" breaks the local rules (prefix, hyphen, uppercase); WHM gets to decide.
        $created = Whm::accounts()->create((new NewAccount(username: 'test-Acme', domain: ' Acme.Example '))->asGiven());

        $fake->assertCalled('createacct', static fn (array $params): bool => $params === ['username' => 'test-Acme', 'domain' => ' Acme.Example ']);
        self::assertNull($created->password);
        self::assertSame('test-Acme', $created->username);
    }

    #[Test]
    public function create_takes_a_shorter_timeout_for_queued_jobs(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        Whm::accounts()->create(new NewAccount(username: 'acme', domain: 'acme.example', password: 'S3cure!pass'), timeout: 60);

        $fake->assertCalled('createacct', static fn (array $params, WhmRequest $request): bool => $request->timeout === 60);
    }

    #[Test]
    public function create_refuses_a_timeout_below_one_second(): void
    {
        $fake = Whm::fake();

        try {
            Whm::accounts()->create(new NewAccount(username: 'acme', domain: 'acme.example'), timeout: 0);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $fake->assertNothingSent();
        }
    }

    #[Test]
    public function create_or_recover_returns_an_account_whm_made_before_the_timeout(): void
    {
        Event::fake([AccountCreated::class]);
        $fake = Whm::fake([
            'createacct' => Whm::connectionError('cURL error 28: Operation timed out after 120000 milliseconds with 0 bytes received'),
            'accountsummary' => Whm::response(['acct' => [Responses::account(['user' => 'acme', 'domain' => 'acme.example', 'unix_startdate' => time()])]]),
        ]);

        $account = Whm::accounts()->createOrRecover(new NewAccount(username: 'acme', domain: 'Acme.Example'));

        self::assertTrue($account->recovered);
        self::assertSame('acme', $account->username);
        self::assertSame('acme.example', $account->domain);

        // The password handed back is the one createacct was sent.
        $sent = $fake->recorded('createacct')[0]->params['password'] ?? null;
        self::assertIsString($sent);
        self::assertSame($sent, $account->password);

        Event::assertDispatched(AccountCreated::class, static fn (AccountCreated $event): bool => $event->account->recovered && $event->account->password === null);
    }

    #[Test]
    public function create_or_recover_rethrows_when_retrying_is_safe_or_the_name_is_someone_elses(): void
    {
        $timedOut = Whm::connectionError('cURL error 28: Operation timed out after 120000 milliseconds with 0 bytes received');

        $cases = [
            'never reached WHM' => [Whm::connectionError('cURL error 7: Failed to connect'), Whm::response(['acct' => [Responses::account(['user' => 'acme', 'domain' => 'acme.example'])]])],
            'nothing was created' => [$timedOut, Whm::accountNotFound('acme')],
            'another domain owns the name' => [$timedOut, Whm::response(['acct' => [Responses::account(['user' => 'acme', 'domain' => 'other.example'])]])],
        ];

        foreach ($cases as $case => [$createacct, $accountsummary]) {
            Event::fake([AccountCreated::class]);
            Whm::fake(['createacct' => $createacct, 'accountsummary' => $accountsummary]);

            try {
                Whm::accounts()->createOrRecover(new NewAccount(username: 'acme', domain: 'acme.example'));
                self::fail("Expected WhmConnectionFailed: {$case}");
            } catch (WhmConnectionFailed) {
                Event::assertNotDispatched(AccountCreated::class);
            }
        }
    }

    #[Test]
    public function without_a_password_a_strong_one_is_generated_sent_and_returned(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        $account = Whm::accounts()->create(new NewAccount('acme', 'acme.example'));

        self::assertIsString($account->password);
        self::assertSame(24, strlen($account->password));
        self::assertMatchesRegularExpression('/[a-z]/', $account->password);
        self::assertMatchesRegularExpression('/[A-Z]/', $account->password);
        self::assertMatchesRegularExpression('/\d/', $account->password);
        self::assertMatchesRegularExpression('/[^a-zA-Z\d]/', $account->password);
        $fake->assertCalled('createacct', static fn (array $params): bool => $params['password'] === $account->password);

        self::assertNotSame($account->password, Whm::accounts()->create(new NewAccount('acme', 'acme.example'))->password);
    }

    #[Test]
    public function a_given_password_is_returned_and_never_replaced(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        self::assertSame('S3cure!pass', Whm::accounts()->create(new NewAccount('acme', 'acme.example', password: 'S3cure!pass'))->password);
        self::assertSame('From-extra-1', Whm::accounts()->create(new NewAccount('acme', 'acme.example', extra: ['password' => 'From-extra-1']))->password);

        $fake->assertCalled('createacct', static fn (array $params): bool => $params['password'] === 'From-extra-1');
    }

    #[Test]
    public function the_created_password_stays_out_of_dumps_and_the_event(): void
    {
        Event::fake([AccountCreated::class]);
        Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        $account = Whm::accounts()->create(new NewAccount('acme', 'acme.example', password: 'S3cure!pass'));

        self::assertStringNotContainsString('S3cure!pass', print_r($account, true));
        Event::assertDispatched(AccountCreated::class, static fn (AccountCreated $event): bool => $event->account->password === null
            && $event->account->username === 'acme');
    }

    #[Test]
    public function an_invalid_username_is_refused_before_calling_whm(): void
    {
        $fake = Whm::fake();

        try {
            Whm::accounts()->create(new NewAccount('test-site'));
            self::fail('Expected InvalidUsername');
        } catch (InvalidUsername) {
        }

        $fake->assertNothingSent();
    }

    #[Test]
    public function a_new_account_keeps_its_password_out_of_dumps(): void
    {
        $dump = print_r(new NewAccount('acme', password: 'hunter2'), true);

        self::assertStringNotContainsString('hunter2', $dump);
    }

    #[Test]
    public function accounts_are_listed_as_typed_objects(): void
    {
        Whm::fake(['listaccts' => Whm::response(['acct' => [
            Responses::account(),
            Responses::account(['user' => 'bob', 'domain' => 'bob.example', 'suspended' => 1, 'suspendreason' => 'Unpaid', 'email' => '*unknown*']),
        ]])]);

        $accounts = Whm::accounts()->list();

        self::assertCount(2, $accounts);
        self::assertInstanceOf(Account::class, $accounts[0]);
        self::assertSame('starter', $accounts[0]->package);
        self::assertFalse($accounts[0]->suspended);
        self::assertNull($accounts[0]->suspendReason);
        self::assertSame('2026-01-01', $accounts[0]->createdAt?->toDateString());
        self::assertTrue($accounts[1]->isSuspended());
        self::assertSame('Unpaid', $accounts[1]->suspendReason);
        self::assertNull($accounts[1]->email);
    }

    #[Test]
    public function accounts_carry_suspension_time_lock_limits_and_settings(): void
    {
        Whm::fake(['accountsummary' => Whm::response(['acct' => [Responses::account([
            'suspended' => 1,
            'suspendreason' => 'Unpaid',
            'suspendtime' => 1767312000,
            'is_locked' => 1,
            'ipv6' => ['2001:db8::20'],
            'backup' => 1,
            'shell' => '/usr/local/cpanel/bin/noshell',
            'theme' => 'jupiter',
            'inodesused' => 1520,
            'inodeslimit' => 'unlimited',
            'max_email_per_hour' => 500,
            'maxpop' => 'unlimited',
            'maxsql' => 10,
            'maxaddons' => 0,
            'maxsub' => 'unlimited',
            'maxparked' => 5,
            'maxftp' => 2,
        ])]])]);

        $account = Whm::accounts()->find('acme');

        self::assertSame('2026-01-02', $account?->suspendedAt?->toDateString());
        self::assertTrue($account?->locked);
        self::assertSame(['2001:db8::20'], $account?->ipv6);
        self::assertTrue($account?->backupEnabled);
        self::assertSame('/usr/local/cpanel/bin/noshell', $account?->shell);
        self::assertSame('jupiter', $account?->theme);
        self::assertSame('home', $account?->partition);
        self::assertSame('1520', $account?->inodesUsed);
        self::assertSame('unlimited', $account?->inodesLimit);
        self::assertSame('500', $account?->maxEmailsPerHour);
        self::assertSame(['unlimited', '10', '0', 'unlimited', '5', '2'], [
            $account?->maxEmailAccounts, $account?->maxDatabases, $account?->maxAddonDomains,
            $account?->maxSubdomains, $account?->maxAliases, $account?->maxFtpAccounts,
        ]);
    }

    #[Test]
    public function an_active_account_has_no_suspension_time(): void
    {
        Whm::fake(['accountsummary' => Whm::response(['acct' => [Responses::account(['suspendtime' => 0])]])]);

        $account = Whm::accounts()->find('acme');

        self::assertNull($account?->suspendedAt);
        self::assertFalse($account?->locked);
        self::assertSame([], $account?->ipv6);
    }

    #[Test]
    public function new_accounts_send_their_typed_overrides(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme'])]);

        Whm::accounts()->create(new NewAccount(
            username: 'acme',
            domain: 'acme.example',
            password: 'S3cure!pass',
            customIp: '203.0.113.30',
            quotaMb: 5_120,
            bandwidthMb: 'unlimited',
            featureList: 'basic',
            owner: 'reseller1',
            maxEmailsPerHour: 200,
            language: 'fr',
            shell: false,
        ));

        $fake->assertCalled('createacct', static fn (array $params): bool => $params === [
            'username' => 'acme',
            'domain' => 'acme.example',
            'password' => 'S3cure!pass',
            'customip' => '203.0.113.30',
            'quota' => 5_120,
            'bwlimit' => 'unlimited',
            'featurelist' => 'basic',
            'owner' => 'reseller1',
            'max_email_per_hour' => 200,
            'language' => 'fr',
            'hasshell' => 0,
        ]);
    }

    #[Test]
    public function filters_and_searches_are_passed_to_listaccts(): void
    {
        $fake = Whm::fake(['listaccts' => Whm::response(['acct' => []])]);

        Whm::accounts()->list(Filter::where('domain', 'contains', 'acme'));
        Whm::accounts()->search('acme.example', SearchType::Domain, exact: true);
        Whm::accounts()->search('acme.co');

        $fake->assertCalled('listaccts', static fn (array $params): bool => ($params['api.filter.a.arg0'] ?? null) === 'acme')
            ->assertCalled('listaccts', static fn (array $params): bool => $params === ['searchtype' => 'domain', 'search' => 'acme.example', 'searchmethod' => 'exact'])
            ->assertCalled('listaccts', static fn (array $params): bool => $params === ['searchtype' => 'user', 'search' => 'acme\.co', 'searchmethod' => 'regex']);
    }

    #[Test]
    public function find_returns_null_when_the_account_does_not_exist(): void
    {
        Whm::fake(['accountsummary' => Whm::sequence(
            Whm::response(['acct' => [Responses::account()]]),
            Whm::failure('Account does not exist.'),
            Whm::failure('Something else broke.'),
        )]);

        self::assertSame('acme.example', Whm::accounts()->find('ACME')?->domain);
        self::assertFalse(Whm::accounts()->exists('ghost'));

        $this->expectException(WhmCommandFailed::class);
        $this->expectExceptionMessage('Something else broke.');

        Whm::accounts()->find('broken');
    }

    #[Test]
    public function a_missing_account_throws_account_not_found_however_whm_words_it(): void
    {
        $reasons = [
            'You do not have a user named "ghost".',
            'Account does not exist.',
            'The user ghost does not exist.',
            'No such user: ghost',
        ];

        foreach ($reasons as $reason) {
            Whm::fake(['suspendacct' => Whm::failure($reason)]);

            try {
                Whm::suspensions()->suspend('ghost');
                self::fail("Expected AccountNotFound for: {$reason}");
            } catch (AccountNotFound $accountNotFound) {
                self::assertSame('suspendacct', $accountNotFound->function());
                self::assertSame($reason, $accountNotFound->reason());
                self::assertStringContainsString('find()', $accountNotFound->hint());
            }
        }

        Whm::fake(['accountsummary' => Whm::accountNotFound('ghost')]);
        self::assertNull(Whm::accounts()->find('ghost'));
    }

    #[Test]
    public function other_missing_things_are_not_mistaken_for_a_missing_account(): void
    {
        foreach (['The package "gold" does not exist.', 'The domain does not exist.', 'You do not have permission to do that.'] as $reason) {
            $exception = WhmCommandFailed::classify('changepackage', WhmResponse::fromArray(['metadata' => ['result' => 0, 'reason' => $reason]]));

            self::assertNotInstanceOf(AccountNotFound::class, $exception, $reason);
        }
    }

    #[Test]
    public function username_availability_checks_local_rules_then_whm(): void
    {
        $fake = Whm::fake(['verify_new_username' => Whm::sequence(Whm::response(), Whm::failure('This username is taken.'))]);

        self::assertFalse(Whm::accounts()->isUsernameAvailable('root'));
        self::assertTrue(Whm::accounts()->isUsernameAvailable('acme'));
        self::assertFalse(Whm::accounts()->isUsernameAvailable('taken'));

        $fake->assertCalledTimes('verify_new_username', 2);
    }

    #[Test]
    public function a_token_without_the_privilege_is_not_reported_as_a_taken_name(): void
    {
        Whm::fake(['verify_new_username' => Whm::failure('Access denied')]);

        $this->expectException(WhmPermissionDenied::class);

        Whm::accounts()->isUsernameAvailable('acme');
    }

    #[Test]
    public function extra_parameters_cannot_replace_the_validated_username(): void
    {
        $fake = Whm::fake(['createacct' => Whm::response(['user' => 'acme']), 'modifyacct' => Whm::response()]);

        Whm::accounts()->create(new NewAccount('acme', 'acme.example', extra: ['username' => 'Root;', 'maxftp' => 5]));
        Whm::accounts()->modify('acme', ['user' => 'other', 'CONTACTEMAIL' => 'a@acme.example']);

        $fake->assertCalled('createacct', static fn (array $params): bool => $params['username'] === 'acme' && $params['maxftp'] === 5);
        $fake->assertCalled('modifyacct', static fn (array $params): bool => $params['user'] === 'acme' && $params['CONTACTEMAIL'] === 'a@acme.example');
    }

    #[Test]
    public function accounts_can_be_removed_repassworded_repackaged_and_modified(): void
    {
        $fake = Whm::fake(['*' => Whm::response()]);

        Whm::accounts()->remove('acme', keepDns: true);
        Whm::accounts()->changePassword('acme', 'n3w-Pass', syncDatabasePasswords: true);
        Whm::accounts()->changePackage('acme', 'pro');
        Whm::accounts()->modify('acme', ['CONTACTEMAIL' => 'new@acme.example']);

        $fake->assertCalled('removeacct', static fn (array $p, WhmRequest $r): bool => $p === ['user' => 'acme', 'keepdns' => 1] && $r->method === HttpMethod::Post)
            ->assertCalled('passwd', static fn (array $p, WhmRequest $r): bool => $p['db_pass_update'] === 1 && $r->method === HttpMethod::Post)
            ->assertCalled('changepackage', static fn (array $p): bool => $p === ['user' => 'acme', 'pkg' => 'pro'])
            ->assertCalled('modifyacct', static fn (array $p): bool => $p === ['user' => 'acme', 'CONTACTEMAIL' => 'new@acme.example']);
    }

    #[Test]
    public function remove_if_exists_treats_an_already_removed_account_as_done(): void
    {
        Event::fake([AccountRemoved::class]);
        $fake = Whm::fake(['removeacct' => Whm::sequence(Whm::response(), Whm::accountNotFound('acme'), Whm::failure('Disk quota exceeded.'))]);

        self::assertTrue(Whm::accounts()->removeIfExists('acme', keepDns: true));
        self::assertFalse(Whm::accounts()->removeIfExists('acme'));

        Event::assertDispatchedTimes(AccountRemoved::class, 1);
        $fake->assertCalled('removeacct', static fn (array $p): bool => $p === ['user' => 'acme', 'keepdns' => 1]);

        // Any other failure still throws.
        $this->expectException(WhmCommandFailed::class);
        $this->expectExceptionMessage('Disk quota exceeded.');

        Whm::accounts()->removeIfExists('acme');
    }

    #[Test]
    public function modules_are_macroable(): void
    {
        Whm::fake(['listaccts' => Whm::response(['acct' => [Responses::account(), Responses::account(['user' => 'bob', 'owner' => 'reseller1'])]])]);

        Accounts::macro('ownedBy', function (string $owner) {
            /** @var Accounts $this */
            return $this->list()->where('owner', $owner)->values();
        });

        self::assertSame(['bob'], Whm::accounts()->ownedBy('reseller1')->pluck('username')->all());
    }
}
