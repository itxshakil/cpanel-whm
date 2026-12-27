<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Events\WhmFunctionSucceeded;
use Itxshakil\CpanelWhm\Exceptions\InvalidConfiguration;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Exceptions\WhmHttpError;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use Itxshakil\CpanelWhm\WhmClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class CpanelLoginTest extends TestCase
{
    private const string LOGIN = 'https://server.example.com:2083/cpsess1234567890/login/?session=acme%3aSESSION-SECRET';

    /**
     * @param  array<string, mixed>  $cpanel
     */
    private function fakeSession(array $cpanel = []): void
    {
        Http::fake([
            '*/json-api/create_user_session*' => Http::response(Responses::envelope([
                'url' => self::LOGIN, 'session' => 'acme:SESSION-SECRET', 'cp_security_token' => '/cpsess1234567890', 'expires' => 1_900_000_000,
            ])),
            '*/cpsess1234567890/login/*' => Http::response('', 301, ['Set-Cookie' => 'cpsession=COOKIE; path=/', 'Location' => '/cpsess1234567890/']),
            ...$cpanel,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function uapi(mixed $data = null, array $extra = []): array
    {
        return ['status' => 1, 'data' => $data, 'errors' => null, 'warnings' => null, 'messages' => null, 'metadata' => [], ...$extra];
    }

    #[Test]
    public function a_session_signs_in_once_and_talks_to_cpanel(): void
    {
        $this->fakeSession(['*/cpsess1234567890/execute/*' => Http::response(self::uapi(['name' => 'shop']))]);

        $user = Whm::asUser('Acme')->session();
        $user->uapi('WebApp', 'deploy', ['name' => 'shop']);
        self::assertSame('shop', $user->uapi('WebApp', 'deploy', ['name' => 'shop'])->get('name'));

        Http::assertSentCount(4); // login link, sign-in, two calls
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://server.example.com:2083/cpsess1234567890/execute/WebApp/deploy'
            && $request->isForm()
            && $request->data() === ['name' => 'shop']
            && ! $request->hasHeader('Authorization'));
    }

    #[Test]
    public function an_upload_goes_through_a_session_as_multipart(): void
    {
        $this->fakeSession(['*/execute/Fileman/upload_files' => Http::response(self::uapi(['uploads' => [['file' => 'site.zip', 'status' => 1]]]))]);

        Whm::asUser('acme')->files()->upload(Upload::fromContents('ZIPDATA', 'site.zip'), 'public_html', overwrite: true);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/execute/Fileman/upload_files')
            && $request->isMultipart()
            && $request->hasFile('file-0', 'ZIPDATA', 'site.zip')
            && str_contains($request->body(), "public_html\r\n")
            && str_contains($request->body(), 'name="overwrite"'));
    }

    #[Test]
    public function a_json_body_keeps_nested_values(): void
    {
        $this->fakeSession(['*/execute/Personalization/set' => Http::response(self::uapi([]))]);

        Whm::asUser('acme')->uapiJson('Personalization', 'set', ['personalization' => ['theme' => ['dark' => true]]]);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/execute/Personalization/set')
            && $request->isJson()
            && $request->body() === '{"personalization":{"theme":{"dark":true}}}');
    }

    #[Test]
    public function an_ended_session_is_renewed_once(): void
    {
        $this->fakeSession(['*/execute/*' => Http::sequence()->push('Session expired', 401)->push(self::uapi(['ok' => 1]))]);

        self::assertSame(1, Whm::asUser('acme')->session()->uapi('Email', 'list_pops')->get('ok'));
        Http::assertSentCount(6);
    }

    #[Test]
    public function a_login_that_keeps_failing_is_reported(): void
    {
        $this->fakeSession(['*/execute/*' => Http::response('Denied', 401)]);

        $this->expectException(WhmHttpError::class);

        Whm::asUser('acme')->session()->uapi('Email', 'list_pops');
    }

    #[Test]
    public function the_login_never_reaches_errors_or_dumps(): void
    {
        foreach (['*/login/*', '*/execute/*'] as $failing) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Whm::purge();
            $fail = static fn (Request $request) => throw new ConnectionException("cURL error 28: Operation timed out for {$request->url()}");
            $this->app?->forgetInstance(\Itxshakil\CpanelWhm\Transport\HttpTransport::class);
            Http::fake([
                '*/json-api/create_user_session*' => Http::response(Responses::envelope(['url' => self::LOGIN, 'session' => 'acme:SESSION-SECRET', 'cp_security_token' => '/cpsess1234567890'])),
                $failing => $fail,
                '*' => Http::response('', 200),
            ]);
            $user = Whm::asUser('acme')->session();

            try {
                $user->uapi('Email', 'list_pops');
                self::fail('Expected WhmConnectionFailed');
            } catch (WhmConnectionFailed $exception) {
                $text = $exception.print_r($user, true);
                self::assertStringNotContainsString('SESSION-SECRET', $text);
                self::assertStringNotContainsString('cpsess1234567890', $text);
                self::assertStringNotContainsString('SECRET-TOKEN-123', print_r($user, true));
            }
        }
    }

    #[Test]
    #[DataProvider('unusableLogins')]
    public function an_unusable_login_is_refused(string $url, string $token): void
    {
        Http::fake(['*' => Http::response(Responses::envelope(['url' => $url, 'cp_security_token' => $token]))]);

        try {
            Whm::asUser('acme')->session()->uapi('Email', 'list_pops');
            self::fail('Expected WhmHttpError');
        } catch (WhmHttpError $exception) {
            self::assertStringContainsString('Could not sign in to cPanel as [acme]', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableLogins(): iterable
    {
        yield 'no address' => ['', '/cpsess1'];
        yield 'plain http' => ['http://server.example.com:2082/cpsess1/login/?session=x', '/cpsess1'];
        yield 'odd token' => ['https://server.example.com:2083/x', '/../evil'];
    }

    #[Test]
    public function a_session_can_not_run_as_another_account(): void
    {
        $this->fakeSession();

        $this->expectException(InvalidArgumentException::class);

        Whm::connection()->signedInAs('acme')->asUser('victim')->uapi('Email', 'list_pops');
    }

    #[Test]
    public function a_module_name_can_not_change_the_address(): void
    {
        $this->fakeSession();

        $this->expectException(InvalidArgumentException::class);

        Whm::asUser('acme')->session()->uapi('../json-api', 'cpanel');
    }

    private function useCpanelToken(): void
    {
        config()->set('cpanel-whm.connections.site', ['api' => 'cpanel', 'host' => 'server.example.com', 'user' => 'acme', 'token' => 'CP-TOKEN']);
    }

    #[Test]
    public function a_cpanel_token_works_without_whm(): void
    {
        $this->useCpanelToken();
        Event::fake([WhmFunctionSucceeded::class]);
        Http::fake(['*' => Http::response(self::uapi([['email' => 'info@acme.example', 'login' => 'info@acme.example']]))]);

        self::assertCount(1, Whm::cpanel('site')->email()->list());
        Event::assertNotDispatched(WhmFunctionSucceeded::class);
    }

    #[Test]
    public function the_doctor_checks_a_cpanel_connection_without_whm_functions(): void
    {
        $this->useCpanelToken();
        Http::fake(['*' => Http::response(self::uapi(['user' => 'acme']))]);

        $this->artisan('whm:doctor', ['--connection' => 'site'])->assertSuccessful();
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_cpanel_token_goes_in_the_header_to_port_2083(): void
    {
        $this->useCpanelToken();
        Http::fake(['*' => Http::response(self::uapi([]))]);

        Whm::cpanel('site')->uapi('Email', 'list_pops', ['regex' => 'info']);

        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://server.example.com:2083/execute/Email/list_pops'
            && $request->header('Authorization') === ['cpanel acme:CP-TOKEN']
            && $request->data() === ['regex' => 'info']);
    }

    #[Test]
    public function a_uapi_failure_is_thrown_with_a_message_for_customers(): void
    {
        $this->useCpanelToken();
        Http::fake(['*' => Http::response(self::uapi(null, ['status' => 0, 'errors' => ['The mailbox already exists.']]))]);

        try {
            Whm::cpanel('site')->uapi('Email', 'add_pop');
            self::fail('Expected UapiCallFailed');
        } catch (UapiCallFailed $exception) {
            self::assertSame('The mailbox already exists.', $exception->publicMessage());
        }
    }

    #[Test]
    public function a_cpanel_token_can_not_call_whm_functions(): void
    {
        $this->useCpanelToken();
        Http::fake();

        try {
            Whm::connection('site')->accounts()->list();
            self::fail('Expected InvalidConfiguration');
        } catch (InvalidConfiguration $exception) {
            self::assertStringContainsString('listaccts', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    #[Test]
    public function a_whm_connection_is_not_a_cpanel_one(): void
    {
        $this->expectException(InvalidConfiguration::class);

        Whm::cpanel('main');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[DataProvider('badCpanelConfigs')]
    public function a_wrong_cpanel_connection_is_refused(array $config): void
    {
        $this->expectException(InvalidConfiguration::class);

        Whm::build(['host' => 'server.example.com', 'token' => 'x', ...$config]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badCpanelConfigs(): iterable
    {
        yield 'no user' => [['api' => 'cpanel']];
        yield 'WHM port' => [['api' => 'cpanel', 'user' => 'acme', 'host' => 'server.example.com:2087']];
        yield 'unknown api' => [['api' => 'plesk']];
    }

    #[Test]
    public function connect_builds_a_client_without_laravels_container(): void
    {
        $client = WhmClient::connect(['host' => 'server.example.com', 'token' => 'x']);

        self::assertSame('https://server.example.com:2087', $client->config()->baseUrl());
    }

    #[Test]
    public function a_file_on_the_whm_api_is_sent_as_multipart(): void
    {
        Http::fake(['*' => Http::response(Responses::envelope([]))]);

        Whm::call('restore_config_from_upload', ['module' => 'Main', 'file' => Upload::fromContents('conf', 'main.conf')]);

        Http::assertSent(static fn (Request $request): bool => $request->isMultipart()
            && $request->hasFile('file', 'conf', 'main.conf')
            && str_contains($request->body(), 'name="api.version"'));
    }

    #[Test]
    public function call_json_sends_the_api_version_and_nested_values(): void
    {
        Http::fake(['*' => Http::response(Responses::envelope([]))]);

        Whm::callJson('php_fpm_config_set', ['config' => [['base_flag_name' => 'pm_max_children', 'value' => '10']]]);

        Http::assertSent(static fn (Request $request): bool => $request->isJson()
            && $request->data() === ['api.version' => 1, 'config' => [['base_flag_name' => 'pm_max_children', 'value' => '10']]]);
    }

    #[Test]
    public function every_exception_has_a_message_that_names_no_server(): void
    {
        Http::fake(['*' => static fn () => throw new ConnectionException('cURL error 7: Failed to connect to server.example.com port 2087')]);

        try {
            Whm::server()->version();
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmException $exception) {
            self::assertStringNotContainsString('server.example.com', $exception->publicMessage());
            self::assertStringNotContainsString('2087', $exception->publicMessage());
        }
    }
}
