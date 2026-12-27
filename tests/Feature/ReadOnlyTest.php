<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Feature;

use Closure;
use Itxshakil\CpanelWhm\Exceptions\ReadOnlyConnection;
use Itxshakil\CpanelWhm\Facades\Whm;
use Itxshakil\CpanelWhm\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ReadOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cpanel-whm.connections.main.read_only', true);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    #[Test]
    #[DataProvider('changes')]
    public function a_change_is_refused_before_it_is_sent(Closure $change): void
    {
        $fake = Whm::fake()->allowStrayCalls();

        try {
            $change();
            self::fail('Expected ReadOnlyConnection');
        } catch (ReadOnlyConnection) {
            $fake->assertNothingSent();
        }
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function changes(): iterable
    {
        yield 'module' => [static fn () => Whm::suspensions()->suspend('acme')];
        yield 'raw call' => [static fn () => Whm::call('removeacct', ['user' => 'acme'])];
        yield 'json call' => [static fn () => Whm::callJson('php_fpm_config_set', ['config' => []])];
        yield 'unknown function' => [static fn () => Whm::call('plugin_function')];
        yield 'function with a query' => [static fn () => Whm::call('listaccts?x=1')];
        yield 'UAPI' => [static fn () => Whm::asUser('acme')->email()->delete('info@acme.example')];
        yield 'UAPI through cpanel' => [static fn () => Whm::call('cpanel', ['cpanel_jsonapi_apiversion' => 3, 'cpanel_jsonapi_module' => 'Email', 'cpanel_jsonapi_func' => 'add_pop'])];
        yield 'API 2' => [static fn () => Whm::asUser('acme')->api2('Cron', 'listcron')];
        yield 'upload' => [static fn () => Whm::asUser('acme')->files()->upload(__FILE__)];
        yield 'login link' => [static fn () => Whm::sessions()->create('acme')];
        yield 'batch' => [static fn () => Whm::batch()->add('version')->add('removeacct', ['user' => 'acme'])->send()];
        yield 'raw batch' => [static fn () => Whm::call('batch', ['command' => ['version', 'removeacct?user=acme']])];
        yield 'batch with a repeated parameter' => [static fn () => Whm::call('batch', ['command' => 'uapi_cpanel?cpanel.module=Email&cpanel.function=list_pops&cpanel.function=delete_pop'])];
        yield 'nested batch' => [static fn () => Whm::call('batch', ['command' => 'batch?command=version'])];
        yield 'timeout copy' => [static fn () => Whm::timeout(5)->withoutRetries()->call('killacct')];
    }

    #[Test]
    public function reads_still_work(): void
    {
        $fake = Whm::fake(['*' => Whm::response(['version' => '11.138'])]);

        Whm::server()->version();
        Whm::call('uapi_cpanel', ['cpanel.user' => 'acme', 'cpanel.module' => 'Email', 'cpanel.function' => 'list_pops']);
        Whm::batch()->add('version')->add('accountsummary', ['user' => 'acme'])->send();

        $fake->assertCalled('batch');
    }

    #[Test]
    public function text_from_env_switches_it(): void
    {
        foreach (['yes' => true, 'on' => true, '1' => true, 'true' => true, 'no' => false, 'off' => false, '0' => false, '' => false, 'false' => false] as $value => $expected) {
            $config = Whm::build(['host' => 'a.example', 'token' => 'x', 'read_only' => (string) $value])->config();
            self::assertSame($expected, $config->readOnly, (string) $value);
            self::assertSame($expected, $config->withoutRetries()->readOnly);
        }
    }
}
