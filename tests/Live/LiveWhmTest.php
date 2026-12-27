<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Tests\Live;

use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Facades\Whm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ZipArchive;

/**
 * Checks the behaviour the fakes can only assume: the shapes and encodings a
 * real WHM uses. Reads only, unless WHM_LIVE_WRITE=1.
 */
#[Group('live')]
final class LiveWhmTest extends LiveTestCase
{
    #[Test]
    public function the_server_answers_reads_with_the_token(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+/', Whm::server()->version());
        self::assertNotSame('', Whm::server()->hostname());
        self::assertNotSame([], Whm::server()->privileges());

        self::assertTrue(Whm::accounts()->search('nosuch'.bin2hex(random_bytes(3)), exact: true)->isEmpty());
        self::assertNull(Whm::packages()->info('nosuch'.bin2hex(random_bytes(3))));
        Whm::accounts()->list();
    }

    /**
     * RELEASING.md: WHM must accept the repeated command, command-1 parameters,
     * including a command that has its own parameters.
     */
    #[Test]
    public function a_batch_with_parameters_is_accepted(): void
    {
        $results = Whm::batch()
            ->add('version')
            ->add('listpkgs', ['want' => 'all'])
            ->send();

        self::assertTrue($results->successful(), 'The batch should succeed: '.json_encode(array_map(static fn ($f) => $f->getMessage(), $results->failures())));
        self::assertCount(2, $results);
        $version = $results[0]->get('version');
        self::assertIsString($version);
        self::assertMatchesRegularExpression('/^\d+\.\d+/', $version);
    }

    /**
     * RELEASING.md: cPanel's spec doesn't document how a failed UAPI call
     * inside uapi_cpanel looks; this proves UapiCallFailed reads it.
     */
    #[Test]
    public function a_failed_uapi_call_is_reported_as_uapi_call_failed(): void
    {
        $account = self::requireEnv('WHM_LIVE_ACCOUNT', 'run UAPI checks as an existing account');

        try {
            Whm::asUser($account)->uapi('DomainInfo', 'single_domain_data', ['domain' => 'no-such-domain-'.bin2hex(random_bytes(3)).'.invalid']);
            self::fail('Expected UapiCallFailed');
        } catch (UapiCallFailed $uapiCallFailed) {
            self::assertSame('DomainInfo', $uapiCallFailed->module());
            self::assertNotSame([], $uapiCallFailed->errors());
        }
    }

    /**
     * What only a real cPanel can prove: signing in, uploading, unpacking,
     * trashing, cron, and which way round a forwarder comes back. Runs in the
     * throwaway account only.
     */
    private function checkInsideTheAccount(string $username): void
    {
        $user = Whm::asUser($username);
        $files = $user->files();
        $zip = (string) tempnam(sys_get_temp_dir(), 'cpanel-whm');
        $archive = new ZipArchive;
        self::assertTrue($archive->open($zip, ZipArchive::OVERWRITE));
        $archive->addFromString('live/hello.txt', 'hello from the archive');
        $archive->close();

        try {
            $files->upload(Upload::fromPath($zip, 'live.zip'), 'public_html');
        } finally {
            unlink($zip);
        }

        $names = static fn (string $folder): array => $files->list($folder)->pluck('name')->all();
        self::assertContains('live.zip', $names('public_html'));

        $files->extract('public_html/live.zip', 'public_html');
        self::assertSame('hello from the archive', $files->read('public_html/live/hello.txt'));

        $files->write('public_html/live/hello.txt', "changed: é\n");
        self::assertSame("changed: é\n", $files->read('public_html/live/hello.txt'));

        // Two paths in one call: cPanel must answer one row for each.
        $files->trash(['public_html/live', 'public_html/live.zip']);
        self::assertNotContains('live', $names('public_html'));
        self::assertNotContains('live.zip', $names('public_html'));

        $cron = $user->cron();
        $first = $cron->add('0 3 1 1 *', '/bin/true first');
        $second = $cron->add('0 4 1 1 *', '/bin/true second');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue($cron->delete($first));
        self::assertSame(['/bin/true second'], $cron->list()->pluck('command')->all());
        self::assertTrue($cron->delete($second));

        $domain = (string) Whm::accounts()->find($username)?->domain;
        $user->email()->addForwarder("in@{$domain}", 'out@example.com');
        $forwarder = $user->email()->forwarders($domain)->first();
        self::assertSame(["in@{$domain}", 'out@example.com'], [$forwarder?->address, $forwarder?->destination]);

        $ftp = $user->ftp()->create("john.doe@{$domain}", 'public_html');
        self::assertContains($ftp->login, $user->ftp()->list()->pluck('login')->all());
        $user->ftp()->delete($ftp->login);

        $user->backups()->list();
        $user->resourceUsage();
    }

    #[Test]
    public function an_account_can_be_created_found_suspended_and_removed(): void
    {
        if (self::env('WHM_LIVE_WRITE') !== '1') {
            self::markTestSkipped('Set WHM_LIVE_WRITE=1 (and WHM_LIVE_DOMAIN) to create and remove a throwaway account.');
        }

        $parent = self::requireEnv('WHM_LIVE_DOMAIN', 'pick the domain the throwaway account is created under');
        $username = 'cwlive'.bin2hex(random_bytes(3));

        $created = Whm::accounts()->create(new NewAccount(
            username: $username,
            domain: "{$username}.{$parent}",
            package: self::env('WHM_LIVE_PACKAGE'),
        ));

        try {
            $found = Whm::accounts()->find($created->username);
            self::assertSame("{$username}.{$parent}", $found?->domain);

            Whm::suspensions()->suspend($created->username, 'cpanel-whm live test');
            $suspended = Whm::accounts()->find($created->username);
            self::assertTrue($suspended?->suspended);

            Whm::suspensions()->unsuspend($created->username);
            $unsuspended = Whm::accounts()->find($created->username);
            self::assertFalse($unsuspended?->suspended);

            $this->checkInsideTheAccount($created->username);
        } finally {
            Whm::accounts()->remove($created->username);
        }

        self::assertNull(Whm::accounts()->find($created->username));
    }
}
