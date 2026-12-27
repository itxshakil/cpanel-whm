<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * What a real cPanel & WHM 11.138 server answered, and no fake had shown.
 */
final class LiveFindingsTest extends TestCase
{
    #[Test]
    public function a_search_without_matches_is_an_empty_list(): void
    {
        Whm::fake(['listaccts' => Whm::failure('No accounts found.')]);

        self::assertTrue(Whm::accounts()->search('nobody')->isEmpty());
        self::assertTrue(Whm::accounts()->list()->isEmpty());
    }

    #[Test]
    public function a_missing_package_is_null(): void
    {
        Whm::fake(['getpkginfo' => Whm::failure('Failed to load package “gone”: No such file or directory')]);

        self::assertNull(Whm::packages()->info('gone'));
    }

    #[Test]
    public function an_answer_that_can_not_be_read_did_reach_the_server(): void
    {
        Http::fake(['*' => static fn () => throw new ConnectionException('An error was encountered while creating the response')]);

        try {
            Whm::server()->services();
            self::fail('Expected WhmConnectionFailed');
        } catch (WhmConnectionFailed $exception) {
            self::assertTrue($exception->mayHaveReachedServer());
            self::assertStringNotContainsString('Could not reach', $exception->getMessage());
            self::assertStringContainsString('one service', $exception->hint());
        }
    }

    /**
     * WHM's "cpanel" function answers without the metadata every other one has.
     */
    #[Test]
    public function the_cpanel_function_answers_without_metadata(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['cpanelresult' => ['apiversion' => 2, 'module' => 'Cron', 'func' => 'listcron', 'event' => ['result' => 1], 'data' => [['linekey' => 'k', 'count' => 1, 'command' => 'run', 'minute' => '0'], ['count' => 2]]]])
            ->push(['apiversion' => 3, 'module' => 'Email', 'func' => 'list_pops', 'result' => ['status' => 1, 'data' => [['email' => 'a@acme.example']], 'errors' => null]])]);

        self::assertSame('run', Whm::asUser('acme')->cron()->list()->firstOrFail()->command);
        self::assertSame('a@acme.example', Whm::call('cpanel', ['cpanel_jsonapi_user' => 'acme', 'cpanel_jsonapi_apiversion' => 3, 'cpanel_jsonapi_module' => 'Email', 'cpanel_jsonapi_func' => 'list_pops'])->get('result.data.0.email'));
    }

    #[Test]
    public function the_cpanel_functions_own_errors_are_thrown_with_their_reason(): void
    {
        $error = ['data' => ['reason' => 'User parameter is invalid or was not supplied', 'result' => '0'], 'type' => 'text', 'error' => 'User parameter is invalid or was not supplied'];
        Http::fake(['*' => Http::sequence()->push(['cpanelresult' => $error])->push($error)]);

        foreach ([2, 3] as $version) {
            try {
                Whm::call('cpanel', ['cpanel_jsonapi_user' => 'gone', 'cpanel_jsonapi_apiversion' => $version, 'cpanel_jsonapi_module' => 'Cron', 'cpanel_jsonapi_func' => 'listcron']);
                self::fail('Expected WhmException');
            } catch (WhmException $exception) {
                self::assertStringContainsString('User parameter is invalid', $exception->getMessage());
            }
        }
    }
}
