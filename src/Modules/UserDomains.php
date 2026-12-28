<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\AccountDomain;
use Itxshakil\CpanelWhm\Data\HostedDomain;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;

/**
 * Aliases (parked domains) and addon domains of one account:
 * Whm::asUser('acme')->domains()->addAlias('acme.net').
 * Subdomains have their own helper, subdomains().
 */
class UserDomains extends UserModule
{
    /**
     * Every domain of the account with the folder it is served from, in one call:
     * the main domain, addon domains, subdomains and aliases, in that order.
     *
     * @return Collection<int, HostedDomain>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function all(): Collection
    {
        $data = $this->user->api()->domainInfo()->domainsData()->toArray();
        $main = is_array($data['main_domain'] ?? null) ? HostedDomain::fromArray($data['main_domain'], 'main') : null;

        return collect($main === null ? [] : [$main])
            ->concat(array_map(static fn (array $row): HostedDomain => HostedDomain::fromArray($row, 'addon'), self::rows($data['addon_domains'] ?? null)))
            ->concat(array_map(static fn (array $row): HostedDomain => HostedDomain::fromArray($row, 'sub'), self::rows($data['sub_domains'] ?? null)))
            ->concat(array_map(static fn (string $alias): HostedDomain => new HostedDomain(
                mb_strtolower($alias), 'parked', $main?->documentRoot, $main?->homeDirectory, $main?->ip, $main?->phpVersion,
            ), Value::strings($data['parked_domains'] ?? null)))
            ->filter(static fn (HostedDomain $domain): bool => $domain->domain !== '')
            ->values();
    }

    /**
     * Domains that show the main domain's website.
     *
     * @return Collection<int, AccountDomain>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function aliases(): Collection
    {
        return collect(self::rows($this->user->api()->park()->listparkeddomains()->data))->map(AccountDomain::fromArray(...))->values();
    }

    /**
     * Domains with their own folder and website.
     *
     * @return Collection<int, AccountDomain>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function addons(): Collection
    {
        return collect(self::rows($this->user->api()->addonDomain()->listaddondomains()->data))->map(AccountDomain::fromArray(...))->values();
    }

    /**
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function addAlias(string $domain): UapiResult
    {
        return $this->user->api()->park()->park(domain: $domain);
    }

    /**
     * Delete an alias. Its mailboxes go with it.
     *
     * @throws InvalidArgumentException when the account has no such alias; an addon domain would be left half removed
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function deleteAlias(string $domain): UapiResult
    {
        return $this->user->api()->park()->unpark(domain: $this->named($this->aliases(), $domain, 'alias')->domain);
    }

    /**
     * @param  string  $subdomain  cPanel puts every addon domain on a subdomain of the main domain; this is its label, e.g. "shop"
     * @param  string|null  $documentRoot  relative to the home directory; cPanel picks one when null
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function addAddon(string $domain, string $subdomain, ?string $documentRoot = null): UapiResult
    {
        return $this->user->api()->addonDomain()->addaddondomain(newdomain: $domain, subdomain: $subdomain, dir: $documentRoot);
    }

    /**
     * Delete an addon domain and its subdomain. Its files stay, but its mailboxes go with it.
     *
     * @throws InvalidArgumentException when the account has no such addon domain
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function deleteAddon(string $domain): UapiResult
    {
        $addon = $this->named($this->addons(), $domain, 'addon domain');

        return $this->user->api()->addonDomain()->deladdondomain(domain: $addon->domain, subdomain: $addon->key ?? '');
    }

    /**
     * @param  Collection<int, AccountDomain>  $domains
     */
    private function named(Collection $domains, string $domain, string $kind): AccountDomain
    {
        $domain = mb_strtolower(trim($domain));

        return $domains->first(static fn (AccountDomain $listed): bool => mb_strtolower($listed->domain) === $domain)
            ?? throw new InvalidArgumentException("The account [{$this->user->user()}] has no {$kind} [{$domain}].");
    }
}
