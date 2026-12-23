<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * ConfigStore on PrestaShop's Configuration class. Keys are kept for all shops (id_shop and
 * id_shop_group NULL) or for one shop; Configuration::get() falls back from the shop to its group
 * to all shops by itself.
 */
final class PsConfigStore implements ConfigStore
{
    public function get(string $key, Scope $scope): string
    {
        $value = $scope->isAllShops()
            ? \Configuration::getGlobalValue($key)
            : \Configuration::get($key, null, $scope->shopGroupId, $scope->shopId);

        return is_scalar($value) ? (string) $value : '';
    }

    public function own(string $key, Scope $scope): ?string
    {
        $where = $scope->isAllShops()
            ? 'id_shop IS NULL AND id_shop_group IS NULL'
            : 'id_shop = ' . (int) $scope->shopId;
        $value = \Db::getInstance()->getValue(
            'SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` = \'' . pSQL($key) . '\' AND ' . $where
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    public function set(string $key, string $value, Scope $scope): void
    {
        if ($scope->isAllShops()) {
            \Configuration::updateGlobalValue($key, $value);

            return;
        }
        \Configuration::updateValue($key, $value, false, $scope->shopGroupId, $scope->shopId);
    }

    public function delete(string $key, Scope $scope): void
    {
        if ($scope->isAllShops()) {
            \Db::getInstance()->delete(
                'configuration',
                '`name` = \'' . pSQL($key) . '\' AND id_shop IS NULL AND id_shop_group IS NULL'
            );
        } else {
            \Db::getInstance()->delete('configuration', '`name` = \'' . pSQL($key) . '\' AND id_shop = ' . (int) $scope->shopId);
        }
        // Configuration keeps what it read for the rest of the request, deleted keys too.
        \Configuration::resetStaticCache();
        \Configuration::loadConfiguration();
    }
}
