<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Data\WebApp;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use SensitiveParameter;

/**
 * cPanel's Web Apps: stage a source, configure it, deploy it.
 *
 *     $apps = Whm::asUser('acme')->webApps();
 *     $app = $apps->stageFromGit('shop', 'https://github.com/acme/shop.git');
 *     $apps->configure($app->name, ['startup_command' => 'npm run start']);
 *     $apps->deploy($app->name);   // runs in the background; poll find()
 */
class UserWebApps extends UserModule
{
    /**
     * Staging clones or unpacks the whole source before it answers.
     */
    public const int STAGE_TIMEOUT = 300;

    /**
     * @return Collection<int, WebApp>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function list(): Collection
    {
        return collect(self::rows($this->user->api()->webApp()->list()->data))->map(WebApp::fromArray(...))->values();
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function find(string $name): ?WebApp
    {
        return $this->list()->first(static fn (WebApp $app): bool => $app->name === $name);
    }

    /**
     * Register an app from an archive that is already in the account; see files()->upload().
     *
     * @param  string  $archive  relative to the home directory
     * @param  string|null  $parentDomain  the app is served at <name>.<parent domain>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function stageFromArchive(string $name, string $archive, ?string $parentDomain = null): WebApp
    {
        return $this->stage(['name' => $name, 'source_type' => 'zip', 'source' => $archive, 'parent' => $parentDomain]);
    }

    /**
     * @param  string|null  $sshKeyName  one of the account's SSH keys, for a git@ address
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function stageFromGit(string $name, string $repository, ?string $branch = null, ?string $parentDomain = null, ?string $sshKeyName = null): WebApp
    {
        return $this->stage(['name' => $name, 'source_type' => 'git', 'source' => $repository, 'branch' => $branch, 'parent' => $parentDomain, 'ssh_key_name' => $sshKeyName]);
    }

    /**
     * @param  array<string, mixed>  $settings  WebApp::configure's parameters: build_command, startup_command, output_dir, ...
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function configure(string $name, #[SensitiveParameter] array $settings): UapiResult
    {
        return $this->user->uapi('WebApp', 'configure', [...$settings, 'name' => $name]);
    }

    /**
     * Build and start the app in the background. This signs in to cPanel: started
     * through WHM, the first app of an account never gets its container.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function deploy(string $name): UapiResult
    {
        return $this->user->session()->uapi('WebApp', 'deploy', ['name' => $name]);
    }

    /**
     * Fetch the source again (for Git) and deploy it.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function redeploy(string $name): UapiResult
    {
        return $this->user->session()->uapi('WebApp', 'redeploy', ['name' => $name]);
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function start(string $name): UapiResult
    {
        return $this->user->api()->webApp()->start(name: $name);
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function stop(string $name): UapiResult
    {
        return $this->user->api()->webApp()->stop(name: $name);
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function restart(string $name): UapiResult
    {
        return $this->user->api()->webApp()->restart(name: $name);
    }

    /**
     * The last lines of the app's output, or of its build.
     *
     * @return list<string>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function logs(string $name, bool $build = false, ?int $lines = null): array
    {
        return Value::strings($this->user->api()->webApp()->fetchLogs(logType: $build ? 'build' : 'app', name: $name, lines: $lines)->get('lines'));
    }

    /**
     * Delete the app and its files for good.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function delete(string $name): UapiResult
    {
        return $this->user->api()->webApp()->delete(name: $name, verify: true);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function stage(array $params): WebApp
    {
        return WebApp::fromArray($this->user->uapi('WebApp', 'stage', $params, self::STAGE_TIMEOUT)->toArray());
    }
}
