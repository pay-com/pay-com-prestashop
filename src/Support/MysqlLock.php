<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

use PayCom\PrestaShop\Vendor\Commerce\Support\Lock;
use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * commerce-core's Lock on MySQL's GET_LOCK, so the return URL, the webhook and the cron's reconciler
 * never finalize one order at the same time, on one server or several sharing the database.
 * PrestaShop has no lock service of its own (its order-creation lock is per cart, for
 * validateOrder()).
 */
final class MysqlLock implements Lock
{
    /** @var array<string, int> locks this connection holds, so a nested call doesn't wait on itself */
    private $held = [];

    public function synchronized(string $key, int $waitSeconds, callable $fn)
    {
        $name = self::name($key);
        if (isset($this->held[$name])) {
            return $fn();
        }
        $db = \Db::getInstance();
        // Never from PrestaShop's query cache, which would answer the next request without asking MySQL.
        $got = $db->getValue('SELECT GET_LOCK(\'' . pSQL($name) . '\', ' . max(0, $waitSeconds) . ')', false);
        if ((string) $got !== '1') {
            throw new LockNotAcquired('Another request is finalizing this order.');
        }
        $this->held[$name] = 1;
        try {
            return $fn();
        } finally {
            unset($this->held[$name]);
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($name) . '\')', false);
        }
    }

    /** Lock names are server-wide: the database and prefix keep two shops on one server apart. */
    public static function name(string $key): string
    {
        $db = \defined('_DB_NAME_') ? (string) \constant('_DB_NAME_') : '';

        return 'pay_com_' . substr(hash('sha256', $db . '|' . _DB_PREFIX_ . '|' . $key), 0, 48);
    }
}
