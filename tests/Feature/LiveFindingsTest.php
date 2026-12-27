<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Itxshakil\CpanelWhm\Exceptions\WhmConnectionFailed;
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
}
