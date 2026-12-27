<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Data\RemoteServer;
use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Events\WhmFunctionSucceeded;
use Itxshakil\CpanelWhm\Events\WhmRequestSending;
use Itxshakil\CpanelWhm\Events\WhmResponseReceived;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\Fixtures\Responses;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class FinalReviewTest extends TestCase
{
    #[Test]
    public function a_batch_hides_file_text_and_logins_in_events(): void
    {
        $seen = '';
        Event::listen([WhmRequestSending::class, WhmResponseReceived::class, WhmFunctionSucceeded::class], static function (object $event) use (&$seen): void {
            $seen .= serialize($event);
        });
        Whm::fake(['uapi_cpanel' => Whm::uapi(), 'uapi:Fileman::get_file_content' => Whm::uapi(['content' => 'KEY=hunter2 text'])]);
        $file = ['cpanel.user' => 'acme', 'cpanel.module' => 'Fileman', 'dir' => 'public_html'];

        $results = Whm::batch()
            ->add('uapi_cpanel', [...$file, 'cpanel.function' => 'save_file_content', 'content' => 'KEY=hunter2 & more'])
            ->add('uapi_cpanel', [...$file, 'cpanel.function' => 'get_file_content'])
            ->add('uapi_cpanel', ['cpanel.user' => 'acme', 'cpanel.module' => 'WebApp', 'cpanel.function' => 'stage', 'source' => 'https://me:hunter2@github.com/a/b.git'])
            ->send();

        self::assertStringNotContainsString('hunter2', $seen);
        self::assertStringContainsString('public_html', $seen);
        self::assertSame('KEY=hunter2 text', $results[1]->get('uapi.data.content'));
    }

    #[Test]
    public function dump_hides_secrets_with_the_dumper_laravel_already_built(): void
    {
        // A separate process: this one has long since registered everything.
        $code = <<<'PHP'
            require $argv[1];
            dump('a dumper built before any connection exists');
            dump(Itxshakil\CpanelWhm\WhmClient::connect(['host' => 'a.example', 'token' => 'SECRET-TOKEN']));
            dump(new Itxshakil\CpanelWhm\Data\NewAccount('acme', 'acme.example', password: 'SECRET-PASS'));
            PHP;
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg(dirname(__DIR__, 2).'/vendor/autoload.php').' 2>&1');

        self::assertStringContainsString('acme.example', $output);
        self::assertStringNotContainsString('SECRET', $output);
        self::assertTrue(method_exists(RemoteServer::class, '__debugInfo'));
        self::assertStringNotContainsString('SECRET', print_r(new NewAccount('acme', 'acme.example', password: 'SECRET-PASS'), true));
    }

    #[Test]
    public function a_forced_get_never_puts_a_batch_a_file_or_a_login_in_the_address(): void
    {
        Http::fake(['*' => Http::response(Responses::envelope(['uapi' => ['status' => 1], 'result' => []]))]);
        $client = Whm::withHttpMethod(HttpMethod::Get);

        $client->batch()->add('passwd', ['user' => 'acme', 'password' => 'hunter2'])->send();
        $client->asUser('acme')->files()->write('.env', 'hunter2');
        $client->asUser('acme')->webApps()->stageFromGit('shop', 'https://me:hunter2@github.com/a/b.git');

        Http::assertSentCount(3);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'POST' || str_contains($request->url(), 'hunter2'));
    }

    #[Test]
    public function whm_call_does_not_print_a_files_text(): void
    {
        Whm::fake(['uapi_cpanel' => Whm::uapi(['content' => 'hunter2', 'filename' => 'a.txt'])]);

        $this->artisan('whm:call', ['function' => 'uapi_cpanel', 'params' => ['cpanel.user=acme', 'cpanel.module=Fileman', 'cpanel.function=get_file_content'], '--json' => true])
            ->doesntExpectOutputToContain('hunter2')->assertSuccessful();
        $this->artisan('whm:call', ['function' => 'uapi_cpanel', 'params' => ['cpanel.module=Fileman', 'content=hunter2'], '--dry-run' => true])
            ->doesntExpectOutputToContain('hunter2')->assertSuccessful();
    }

    #[Test]
    public function a_change_that_may_have_worked_also_empties_the_cache(): void
    {
        $fake = Whm::fake(['listaccts' => ['acct' => []], 'suspendacct' => Whm::timedOutAfterSending()]);
        Whm::cache(300)->accounts()->list();

        try {
            Whm::suspensions()->suspend('acme');
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed) {
        }

        Whm::cache(300)->accounts()->list();
        $fake->assertCalledTimes('listaccts', 2);
    }
}
