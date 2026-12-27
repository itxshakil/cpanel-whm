<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Events\WhmRequestFailed;
use Itxshakil\CpanelWhm\Exceptions\ReadOnlyConnection;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Support\Redactor;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class SecondReviewTest extends TestCase
{
    #[Test]
    public function an_unset_read_only_setting_follows_the_global_one(): void
    {
        config()->set('cpanel-whm.read_only', true);
        config()->set('cpanel-whm.connections.main.read_only', null);

        self::assertTrue(Whm::connection()->config()->readOnly);
        self::assertTrue(Whm::build(['host' => 'a.example', 'token' => 'x', 'read_only' => null])->config()->readOnly);
    }

    #[Test]
    #[TestWith(['https://169.254.169.254:2083/cpsess1/login/?session=x'])]
    #[TestWith(['https://server.example.com:2083@evil.example:2083/cpsess1/login/?session=x'])]
    public function a_session_only_ever_talks_to_the_configured_host(string $url): void
    {
        Http::fake([
            '*/json-api/create_user_session*' => Http::response(Responses::envelope(['url' => $url, 'cp_security_token' => '/cpsess1'])),
            '*' => Http::response(['status' => 1, 'data' => []]),
        ]);

        Whm::asUser('acme')->session()->uapi('Email', 'passwd_pop', ['password' => 'x']);

        foreach (Http::recorded() as [$request]) {
            self::assertInstanceOf(Request::class, $request);
            self::assertSame('server.example.com', parse_url($request->url(), PHP_URL_HOST));
        }
    }

    #[Test]
    public function a_login_on_another_port_is_refused(): void
    {
        Http::fake(['*' => Http::response(Responses::envelope(['url' => 'https://server.example.com:22/cpsess1/login/', 'cp_security_token' => '/cpsess1']))]);

        $this->expectException(WhmHttpError::class);

        Whm::asUser('acme')->session()->uapi('Email', 'list_pops');
    }

    #[Test]
    public function secrets_cpanel_repeats_in_an_error_are_masked(): void
    {
        $seen = '';
        Event::listen(WhmRequestFailed::class, static function (WhmRequestFailed $event) use (&$seen): void {
            self::assertInstanceOf(UapiCallFailed::class, $event->exception);
            $seen = $event->exception->getMessage().json_encode($event->exception->result());
        });
        Whm::fake(['uapi_cpanel' => Whm::uapiFailure("fatal: unable to access 'https://bot:hunter2@github.com/a/b.git'")]);

        try {
            Whm::asUser('acme')->webApps()->stageFromGit('shop', 'https://bot:hunter2@github.com/a/b.git');
            self::fail('Expected UapiCallFailed');
        } catch (UapiCallFailed $exception) {
            self::assertStringNotContainsString('hunter2', $exception->getMessage().$seen.$exception->publicMessage());
            self::assertStringContainsString('hunter2', $exception->errors()[0]);
        }
    }

    #[Test]
    #[TestWith(['https://bot:SECRET@github.com/a.git'])]
    #[TestWith(['https://SECRET@github.com/a.git'])]
    #[TestWith(['https://bot:x@SECRET@host/a'])]
    #[TestWith(['https://bot:x/SECRET@host/a'])]
    public function credentials_in_an_address_are_masked(string $url): void
    {
        self::assertStringNotContainsString('SECRET', Redactor::redactString("clone '{$url}' failed"));
    }

    #[Test]
    #[TestWith(['ssh://git@github.com/a.git'])]
    #[TestWith(['https://example.com/path and info@example.com'])]
    #[TestWith(['v=spf1 include:_spf.example.com ~all'])]
    public function ordinary_text_is_left_alone(string $text): void
    {
        self::assertSame($text, Redactor::redactString($text));
    }

    #[Test]
    public function more_secret_names_are_known(): void
    {
        foreach (['sshkeypass', 'envvar_value', 'envvar_value-1', 'envvars', 'pem', 'PrivateExponent', 'private_texts'] as $key) {
            self::assertTrue(Redactor::isSensitiveKey($key), $key);
        }

        self::assertFalse(Redactor::isSensitiveKey('content'));
    }

    #[Test]
    public function dd_shows_no_secret(): void
    {
        $this->fakeLogin();
        $session = Whm::asUser('acme')->session();
        $session->uapi('Email', 'list_pops');
        $dump = '';

        foreach ([Whm::connection(), Whm::connection()->config(), $session, Upload::fromContents('PRIVATE-FILE', 'a.txt')] as $value) {
            $dump .= (new CliDumper)->dump((new VarCloner)->cloneVar($value), true);
        }

        foreach (['SECRET-TOKEN-123', 'cpsess1', 'PRIVATE-FILE', 'COOKIE'] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }
    }

    private function fakeLogin(): void
    {
        Http::fake([
            '*/json-api/create_user_session*' => Http::response(Responses::envelope(['url' => 'https://server.example.com:2083/cpsess1/login/?session=x', 'cp_security_token' => '/cpsess1'])),
            '*/login/*' => Http::response('', 200, ['Set-Cookie' => 'cpsession=COOKIE; path=/']),
            '*/execute/*' => Http::response(['status' => 1, 'data' => []]),
        ]);
    }

    #[Test]
    #[TestWith([' /home/acme'])]
    #[TestWith(["\t/etc/x"])]
    #[TestWith(["public_html/a\0b"])]
    #[TestWith(["public_html/a\nb"])]
    public function a_path_with_hidden_characters_is_not_removed(string $path): void
    {
        $fake = Whm::fake()->allowStrayCalls();

        try {
            Whm::asUser('acme')->files()->delete($path);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $fake->assertNothingSent();
        }
    }

    #[Test]
    public function a_numeric_batch_key_is_refused_cleanly(): void
    {
        config()->set('cpanel-whm.connections.main.read_only', true);
        Whm::fake()->allowStrayCalls();

        $this->expectException(ReadOnlyConnection::class);

        Whm::call('batch', ['command' => 'version', 0 => 'x']); // @phpstan-ignore argument.type
    }

    #[Test]
    public function a_protected_ssh_key_can_be_used_for_git(): void
    {
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi(['name' => 'shop'])]);

        Whm::asUser('acme')->webApps()->stageFromGit('shop', 'git@github.com:a/b.git', sshKeyName: 'deploy', sshKeyPassphrase: 'pp');
        Whm::asUser('acme')->webApps()->redeploy('shop', sshKeyPassphrase: 'pp');

        $fake->assertUapiCalled('acme', 'WebApp', 'stage', static fn (array $p): bool => $p['sshkeypass'] === 'pp');
        $fake->assertUapiCalled('acme', 'WebApp', 'redeploy', static fn (array $p): bool => $p['sshkeypass'] === 'pp');
    }

    #[Test]
    public function an_ftp_account_gets_a_password_when_none_is_given(): void
    {
        $fake = Whm::fake(['uapi_cpanel' => Whm::uapi()]);

        $account = Whm::asUser('acme')->ftp()->create('deploy@acme.example', 'public_html');

        self::assertSame('deploy@acme.example', $account->login);
        $fake->assertUapiCalled('acme', 'Ftp', 'add_ftp', static fn (array $p): bool => $p['pass'] === $account->password && strlen($account->password) >= 12);
        self::assertStringNotContainsString($account->password, print_r($account, true));
    }
}
