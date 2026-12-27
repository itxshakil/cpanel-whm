<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Events\WhmRequestSending;
use Itxshakil\CpanelWhm\Events\WhmResponseReceived;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Exceptions\NoUsernameAvailable;
use Itxshakil\CpanelWhm\Exceptions\ReadOnlyConnection;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmAuthenticationFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Queue\FailWhenMisconfigured;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

final class ReviewFindingsTest extends TestCase
{
    #[Test]
    public function the_global_read_only_switch_covers_connections_without_their_own(): void
    {
        config()->set('cpanel-whm.read_only', 'true');

        self::assertTrue(Whm::connection()->config()->readOnly);
        self::assertTrue(Whm::build(['host' => 'a.example', 'token' => 'x'])->config()->readOnly);
        self::assertFalse(Whm::build(['host' => 'a.example', 'token' => 'x', 'read_only' => false])->config()->readOnly);
        self::assertTrue(Whm::connection()->config()->__debugInfo()['readOnly']);
    }

    #[Test]
    public function file_contents_and_app_secrets_stay_out_of_events(): void
    {
        $seen = '';
        Event::listen([WhmRequestSending::class, WhmResponseReceived::class], static function (object $event) use (&$seen): void {
            $seen .= serialize($event);
        });
        Whm::fake([
            'uapi:Fileman::get_file_content' => Whm::uapi(['content' => 'DB_PASSWORD=hunter2']),
            'uapi_cpanel' => Whm::uapi(),
        ]);
        $user = Whm::asUser('acme');

        self::assertSame('DB_PASSWORD=hunter2', $user->files()->read('.env'));
        $user->files()->write('.env', 'DB_PASSWORD=hunter2');
        $user->webApps()->configure('shop', ['env' => ['KEY' => 'hunter2']]);
        $user->webApps()->configure('shop', ['env_text' => 'KEY=hunter2']);
        $user->webApps()->stageFromGit('shop', 'https://bot:hunter2@github.com/acme/shop.git');

        self::assertStringNotContainsString('hunter2', $seen);
        self::assertStringContainsString('github.com/acme/shop.git', $seen);
    }

    #[Test]
    public function an_api_2_error_without_a_status_is_a_failure(): void
    {
        Whm::fake(['cpanel' => Whm::response(['cpanelresult' => ['apiversion' => 2, 'error' => 'Access denied', 'data' => ['reason' => 'Access denied', 'result' => '0']]])]);

        $this->expectException(UapiCallFailed::class);
        $this->expectExceptionMessageMatches('/Access denied/');

        Whm::asUser('acme')->cron()->list();
    }

    #[Test]
    public function the_job_middleware_does_not_hide_the_error(): void
    {
        $job = new class
        {
            public ?Throwable $failedWith = null;

            public function fail(Throwable $exception): void
            {
                $this->failedWith = $exception;
            }
        };

        try {
            (new FailWhenMisconfigured)->handle($job, static fn () => Whm::connection('missing'));
            self::fail('Expected InvalidConfiguration');
        } catch (InvalidConfiguration $exception) {
            self::assertSame($exception, $job->failedWith);
        }
    }

    #[Test]
    public function an_unknown_batch_key_counts_as_a_change(): void
    {
        config()->set('cpanel-whm.connections.main.read_only', true);
        Whm::fake()->allowStrayCalls();

        $this->expectException(ReadOnlyConnection::class);

        Whm::call('batch', ['command' => 'version', 'command-a' => 'removeacct?user=acme']);
    }

    #[Test]
    public function a_fake_refuses_cpanel_on_a_configured_whm_connection(): void
    {
        Whm::fake();

        $this->expectException(InvalidConfiguration::class);

        Whm::cpanel('main');
    }

    #[Test]
    public function a_fake_keeps_what_an_unset_connection_does_say(): void
    {
        config()->set('cpanel-whm.connections.site', ['api' => 'cpanel', 'user' => 'acme', 'host' => null, 'token' => null]);
        config()->set('cpanel-whm.connections.staging', ['host' => null, 'token' => null, 'read_only' => true]);
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi()]);

        Whm::cpanel('site')->uapi('Email', 'list_pops');
        $fake->assertUapiCalled('acme', 'Email', 'list_pops');

        try {
            Whm::connection('site')->call('version');
            self::fail('Expected InvalidConfiguration');
        } catch (InvalidConfiguration) {
        }

        $this->expectException(ReadOnlyConnection::class);
        Whm::connection('staging')->suspensions()->suspend('acme');
    }

    #[Test]
    public function a_fake_refuses_a_session_on_a_read_only_connection_too(): void
    {
        config()->set('cpanel-whm.connections.main.read_only', true);
        Whm::fake()->allowStrayCalls();

        $this->expectException(ReadOnlyConnection::class);

        Whm::asUser('acme')->session()->uapi('Email', 'list_pops');
    }

    #[Test]
    public function a_file_in_a_json_body_is_refused(): void
    {
        Whm::fake()->allowStrayCalls();

        $this->expectException(InvalidArgumentException::class);

        Whm::asUser('acme')->uapiJson('SSL', 'x', ['list' => [['f' => Upload::fromContents('x', 'a.txt')]]]);
    }

    #[Test]
    public function a_cpanel_user_is_lowercased_like_every_other(): void
    {
        config()->set('cpanel-whm.connections.site', ['api' => 'cpanel', 'host' => 'server.example.com', 'user' => ' Acme ', 'token' => 'x']);
        Http::fake(['*' => Http::response(['status' => 1, 'data' => []])]);

        Whm::cpanel('site')->uapi('Email', 'list_pops');

        Http::assertSent(static fn (Request $request): bool => $request->header('Authorization') === ['cpanel acme:x']);
    }

    #[Test]
    public function a_failed_sign_in_names_cpanels_port_and_says_nothing_was_changed(): void
    {
        Http::fake([
            '*/json-api/create_user_session*' => Http::response(Responses::envelope(['url' => 'https://server.example.com:2083/cpsess1/login/?session=x', 'cp_security_token' => '/cpsess1'])),
            '*/cpsess1/*' => static fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds'),
        ]);

        try {
            Whm::asUser('acme')->session()->uapi('WebApp', 'deploy');
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed $exception) {
            self::assertStringContainsString('server.example.com:2083', $exception->getMessage());
            self::assertStringContainsString('2083', $exception->hint());
            self::assertFalse($exception->mayHaveReachedServer());
        }
    }

    #[Test]
    public function a_rejected_cpanel_token_points_to_cpanel(): void
    {
        config()->set('cpanel-whm.connections.site', ['api' => 'cpanel', 'host' => 'server.example.com', 'user' => 'acme', 'token' => 'x']);
        Http::fake(['*' => Http::response('', 401)]);

        try {
            Whm::cpanel('site')->uapi('Email', 'list_pops');
            self::fail('Expected WhmAuthenticationFailed');
        } catch (WhmAuthenticationFailed $exception) {
            self::assertStringNotContainsString('WHM_TOKEN', $exception->hint());
        }
    }

    #[Test]
    public function a_session_is_asked_for_on_the_configured_host(): void
    {
        $fake = Whm::fake(['create_user_session' => ['url' => 'https://server.example.com:2083/x']]);
        Whm::sessions()->create('acme', preferredDomain: 'server.example.com');
        $fake->assertCalled('create_user_session', static fn (array $p): bool => $p['preferred_domain'] === 'server.example.com');
    }

    #[Test]
    public function running_out_of_usernames_is_a_package_exception(): void
    {
        Whm::fake();

        $this->expectException(NoUsernameAvailable::class);

        Whm::accounts()->suggestUsername('acme', static fn (): bool => true);
    }
}
