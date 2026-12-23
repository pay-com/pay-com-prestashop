<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\AccountMethods as Methods;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Config\ConfigStore;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Which payment methods the merchant's Pay.com account offers, as commerce-core's AccountMethods keeps
 * them (per stack and environment; a failed read keeps the last list; a dropped method stays
 * known), stored where the environment's key is: a shop's own key keeps its list on the shop, a key
 * set for all shops keeps it there, so a shop never shows another key's methods.
 *
 * Read after Connect, after a key is saved, once a day from the cron (each shop with a key of its
 * own, and all shops), and from Refresh on the configuration page; Disconnect drops the list of
 * the environment it disconnects. The checkout gives each listed method a payment option of its
 * own; the cart's session still decides, in the browser, which of them show.
 */
class AccountMethods
{
    /** When the daily refresh last ran (all shops). */
    public const LAST_DAILY = 'PAY_COM_ACCOUNT_METHODS_DAILY';

    private const DAY = 86400;

    /** @var ConfigStore */
    private $config;

    /** @var Settings */
    private $settings;

    /** @var ClientFactory */
    private $clients;

    /** @var Logger */
    private $logger;

    /** @var callable(): int */
    private $clock;

    /** @var callable(): Scope[] */
    private $shops;

    /**
     * @param (callable(): int)|null $clock the time, for tests
     * @param (callable(): Scope[])|null $shops every shop of the installation, for the daily refresh
     */
    public function __construct(ConfigStore $config, Settings $settings, ClientFactory $clients, Logger $logger, ?callable $clock = null, ?callable $shops = null)
    {
        $this->config = $config;
        $this->settings = $settings;
        $this->clients = $clients;
        $this->logger = $logger;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->shops = $shops ?? [self::class, 'allShops'];
    }

    /**
     * @return Scope[]
     */
    public static function allShops(): array
    {
        $scopes = [];
        foreach (\Shop::getShops(false) as $shop) {
            $scopes[] = Scope::shop((int) $shop['id_shop'], (int) $shop['id_shop_group']);
        }

        return $scopes;
    }

    /** Where a scope's list of an environment is kept: where the environment's key is. */
    public function ownerOf(Scope $scope, string $environment): Scope
    {
        if ($scope->isAllShops() || $this->settings->credentials()->ownedBy($environment, Credentials::API_KEY, $scope)) {
            return $scope;
        }

        return Scope::all();
    }

    /**
     * The account's method types in an environment, in Pay.com's order (the card among them), or
     * null when they were never read.
     *
     * @return string[]|null
     */
    public function types(Scope $scope, string $environment): ?array
    {
        return $this->core($this->ownerOf($scope, $environment))->types($environment);
    }

    /** When an environment's list was last read; 0 when never. */
    public function readAt(Scope $scope, string $environment): int
    {
        return $this->core($this->ownerOf($scope, $environment))->readAt($environment);
    }

    /**
     * Why the last read failed (commerce-core's AccountMethods::ERROR_ codes), or null.
     *
     * @return array{code: string, status: int}|null
     */
    public function lastError(Scope $scope, string $environment): ?array
    {
        return $this->core($this->ownerOf($scope, $environment))->lastError($environment);
    }

    /** lastError() for the back office (English, as the rest of the page). */
    public function lastErrorMessage(Scope $scope, string $environment): ?string
    {
        return $this->core($this->ownerOf($scope, $environment))->lastErrorMessage($environment);
    }

    /**
     * The methods with a payment option of their own in the scope's active environment, in
     * checkout order: Apple Pay and Google Pay, the account's list, then what it listed before
     * (kept so their orders still show what they were paid with).
     *
     * @return string[]
     */
    public function catalog(Scope $scope): array
    {
        $environment = $this->settings->environment($scope);

        return $this->core($this->ownerOf($scope, $environment))->catalog($environment);
    }

    /**
     * The catalog's methods the checkout may show now: the wallets and the active environment's list.
     *
     * @return string[]
     */
    public function offered(Scope $scope): array
    {
        $environment = $this->settings->environment($scope);

        return $this->core($this->ownerOf($scope, $environment))->offered($environment);
    }

    /**
     * Read an environment's list with its key. A failure keeps the list it had.
     *
     * @return bool whether it was read
     */
    public function refresh(Scope $scope, string $environment): bool
    {
        if (!Environment::isValid($environment)) {
            return false;
        }
        $owner = $this->ownerOf($scope, $environment);
        $key = $this->settings->credentials()->get($environment, Credentials::API_KEY, $owner);
        if ($key === '') {
            return false;
        }

        return $this->core($owner)->refresh($environment, $this->clients->forKey($key, $environment));
    }

    /**
     * Drop an environment's list at exactly this scope, where its key was disconnected. The
     * methods it had stay known.
     */
    public function forget(Scope $scope, string $environment): void
    {
        if (Environment::isValid($environment)) {
            $this->core($scope)->forget($environment);
        }
    }

    /**
     * Once a day (the cron): read the list of every key, at the scope it is kept (all shops, and
     * each shop with a key of its own).
     *
     * @return int how many lists were read
     */
    public function refreshDaily(): int
    {
        $now = ($this->clock)();
        $last = (int) $this->config->own(self::LAST_DAILY, Scope::all());
        if ($last > 0 && $last + self::DAY > $now) {
            return 0;
        }
        $this->config->set(self::LAST_DAILY, (string) $now, Scope::all());
        $credentials = $this->settings->credentials();
        $read = 0;
        foreach (array_merge([Scope::all()], ($this->shops)()) as $scope) {
            foreach ([Environment::SANDBOX, Environment::LIVE] as $environment) {
                // A shop without a key of its own uses all shops' key, read for all shops.
                if (!$credentials->ownedBy($environment, Credentials::API_KEY, $scope)) {
                    continue;
                }
                if ($this->refresh($scope, $environment)) {
                    ++$read;
                }
            }
        }
        $this->logger->info('Read the Pay.com account\'s payment methods', ['lists' => $read]);

        return $read;
    }

    private function core(Scope $owner): Methods
    {
        return new Methods(new ConfigAccountMethodsStore($this->config, $owner), $this->settings->deployment()->stack(), $this->logger, $this->clock);
    }
}
