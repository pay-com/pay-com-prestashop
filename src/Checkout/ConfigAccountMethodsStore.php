<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Checkout\AccountMethodsStore;
use PayCom\PrestaShop\Config\ConfigStore;
use PayCom\PrestaShop\Config\Scope;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * commerce-core's AccountMethods state in PrestaShop's configuration table, as JSON, at exactly one
 * scope (all shops, or one shop): never another scope's value through PrestaShop's fallback, which
 * would be the list of another key.
 */
final class ConfigAccountMethodsStore implements AccountMethodsStore
{
    public const KEY = 'PAY_COM_ACCOUNT_METHODS';

    /** @var ConfigStore */
    private $config;

    /** @var Scope */
    private $scope;

    public function __construct(ConfigStore $config, Scope $scope)
    {
        $this->config = $config;
        $this->scope = $scope;
    }

    public function load(): array
    {
        $state = json_decode((string) $this->config->own(self::KEY, $this->scope), true);

        return \is_array($state) ? $state : [];
    }

    public function save(array $state): void
    {
        $this->config->set(self::KEY, (string) json_encode($state, JSON_UNESCAPED_SLASHES), $this->scope);
    }
}
