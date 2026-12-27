<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\AccountDomain;
use Itxshakil\CpanelWhm\Data\UapiResult;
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
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function removeAlias(string $domain): UapiResult
    {
        return $this->user->api()->park()->unpark(domain: $domain);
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
     * Remove an addon domain and its subdomain. The files stay.
     *
     * @throws InvalidArgumentException when the account has no such addon domain
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function removeAddon(string $domain): UapiResult
    {
        $domain = mb_strtolower(trim($domain));
        $addon = $this->addons()->first(static fn (AccountDomain $addon): bool => mb_strtolower($addon->domain) === $domain);

        if (! $addon instanceof AccountDomain || $addon->key === null) {
            throw new InvalidArgumentException("The account [{$this->user->user()}] has no addon domain [{$domain}].");
        }

        return $this->user->api()->addonDomain()->deladdondomain(domain: $addon->domain, subdomain: $addon->key);
    }
}
