<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Install;

use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\OrderStates;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Installs and uninstalls what the module keeps in the shop: its tables, its four order states,
 * its hooks and its settings; and brings an earlier install up to date (upgrade/).
 */
class Installer
{
    public const HOOKS = [
        'paymentOptions',
        'displayPaymentReturn',
        'actionFrontControllerSetMedia',
        'actionFrontControllerInitBefore',
        'actionEmailSendBefore',
        'actionOrderStatusUpdate',
        'actionOrderStatusPostUpdate',
        'actionObjectOrderUpdateAfter',
        'actionOrderSlipAdd',
        'displayAdminOrderSide',
        'displayProductAdditionalInfo',
        'displayExpressCheckout',
        'displayCartModalFooter',
        'displayPersonalInformationTop',
        'displayCustomerAccount',
        'moduleRoutes',
        'actionCronJob',
    ];

    /**
     * Left in place by an uninstall (a Reset is one, then an install): without them the shop's orders
     * lose their payments, so a later refund, webhook or saved card would find nothing.
     */
    public const KEPT_TABLES = ['pay_com_order', 'pay_com_refund', 'pay_com_customer', 'pay_com_card', 'pay_com_cart_restore', 'pay_com_held_mail'];

    /** @var \Module */
    private $module;

    public function __construct(\Module $module)
    {
        $this->module = $module;
    }

    public function install(): bool
    {
        return $this->tables() && $this->states() && $this->hooks() && $this->defaults();
    }

    /**
     * What a shop installed with an earlier version lacks, for the upgrade scripts (upgrade/): the
     * tables' new columns, the hooks install() registers, and the menu entries install() shows. Safe
     * to run again.
     */
    public function upgrade(): bool
    {
        $upgraded = $this->tables() && $this->hooks() && $this->showTabs();
        // PrestaShop's combined CSS and JavaScript still hold the earlier version's files.
        \Media::clearCache();

        return $upgraded;
    }

    public function uninstall(): bool
    {
        // Orders keep their states (PrestaShop needs them for history): the module's are left,
        // marked deleted, and taken back on a reinstall. So are the orders' payments and refunds and
        // the customers' cards (KEPT_TABLES). Settings, keys and webhook secrets go; webhook endpoints
        // and keys at Pay.com are the merchant's to remove (Disconnect does it).
        foreach (array_keys(OrderStates::DEFINITIONS) as $name) {
            $id = (int) \Configuration::getGlobalValue($name);
            if ($id > 0) {
                $state = new \OrderState($id);
                if (\Validate::isLoadedObject($state)) {
                    $state->deleted = true;
                    $state->update();
                }
            }
        }
        $db = \Db::getInstance();
        foreach (array_diff(array_keys(self::schema()), self::KEPT_TABLES) as $table) {
            $db->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $table . '`');
        }
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` LIKE \'PAY\\_COM\\_%\' AND `name` NOT LIKE \'PAY\\_COM\\_OS\\_%\'');
        // Configuration keeps what it read for the rest of the request, deleted keys too (a reset installs right after).
        \Configuration::resetStaticCache();
        \Configuration::loadConfiguration();

        return true;
    }

    /** The module's tables, and the columns a table made by an earlier version lacks. */
    public function tables(): bool
    {
        $db = \Db::getInstance();
        foreach (self::schema() as $table => $definition) {
            $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . $table . '` (' . $definition . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
            if (!$db->execute($sql)) {
                return false;
            }
            $rows = $db->executeS('SHOW COLUMNS FROM `' . _DB_PREFIX_ . $table . '`', true, false);
            $existing = array_column(\is_array($rows) ? $rows : [], 'Field');
            foreach (self::columns($definition) as $column => $type) {
                if (!\in_array($column, $existing, true)
                    && !$db->execute('ALTER TABLE `' . _DB_PREFIX_ . $table . '` ADD COLUMN `' . $column . '` ' . $type)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The columns of a table in schema(), one per line there.
     *
     * @return array<string, string> name => type
     */
    private static function columns(string $definition): array
    {
        preg_match_all('/^\s*`(\w+)` (.+?),?$/m', $definition, $lines);

        return array_combine($lines[1], $lines[2]);
    }

    public function states(): bool
    {
        foreach (OrderStates::DEFINITIONS as $name => $definition) {
            $id = (int) \Configuration::getGlobalValue($name);
            $state = new \OrderState($id > 0 ? $id : null);
            if (!\Validate::isLoadedObject($state)) {
                $state = new \OrderState();
            }
            $names = [];
            foreach (\Language::getLanguages(false) as $language) {
                $names[(int) $language['id_lang']] = $definition['name'];
            }
            $state->name = $names;
            $state->color = $definition['color'];
            $state->logable = $definition['logable'];
            $state->paid = $definition['paid'];
            $state->invoice = $definition['invoice'];
            $state->send_email = $definition['send_email'];
            $state->template = [];
            $state->module_name = Settings::MODULE_NAME;
            $state->unremovable = true;
            $state->hidden = false;
            $state->delivery = false;
            $state->shipped = false;
            $state->pdf_invoice = false;
            $state->pdf_delivery = false;
            $state->deleted = false;
            if (!$state->save()) {
                return false;
            }
            \Configuration::updateGlobalValue($name, (int) $state->id);
        }

        return true;
    }

    public function hooks(): bool
    {
        foreach (self::HOOKS as $hook) {
            if (!$this->module->isRegisteredInHook($hook) && !$this->module->registerHook($hook)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Shows the module's tabs it declares visible (Payment > Pay.com), as a new install does:
     * PrestaShop adds a module's tabs only when it installs it, and versions before 1.0.0 installed this one hidden.
     */
    public function showTabs(): bool
    {
        foreach ($this->module->getTabs() as $declared) {
            if (!\is_array($declared) || ($declared['visible'] ?? true) === false) {
                continue;
            }
            $id = (int) \Tab::getIdFromClassName((string) ($declared['class_name'] ?? ''));
            $tab = new \Tab($id > 0 ? $id : null);
            if (!\Validate::isLoadedObject($tab) || $tab->active) {
                continue;
            }
            $tab->active = true;
            if (!$tab->save()) {
                return false;
            }
        }

        return true;
    }

    private function defaults(): bool
    {
        foreach (Settings::DEFAULTS as $key => $value) {
            if (!\Configuration::hasKey($key)) {
                \Configuration::updateGlobalValue($key, $value);
            }
        }
        if ((string) \Configuration::getGlobalValue('PAY_COM_CRON_TOKEN') === '') {
            // Kept encrypted: the cron sends it in a header or the POST body, never in a URL.
            \Configuration::updateGlobalValue('PAY_COM_CRON_TOKEN', (new \PhpEncryption((string) \constant('_NEW_COOKIE_KEY_')))->encrypt(bin2hex(random_bytes(24))));
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    public static function schema(): array
    {
        return [
            'pay_com_order' => '
                `id_pay_com_order` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_order` INT UNSIGNED NOT NULL,
                `id_cart` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_customer` INT UNSIGNED NOT NULL DEFAULT 0,
                `order_reference` VARCHAR(32) NOT NULL DEFAULT \'\',
                `reference` VARCHAR(128) NOT NULL DEFAULT \'\',
                `session_id` VARCHAR(64) NULL,
                `return_token_hash` CHAR(64) NULL,
                `customer_reference` VARCHAR(64) NULL,
                `payment_state` VARCHAR(16) NOT NULL DEFAULT \'pending\',
                `payment_id` VARCHAR(64) NULL,
                `review_payment_id` VARCHAR(64) NULL,
                `capture_charge_id` VARCHAR(64) NULL,
                `in_progress_since` DATETIME NULL,
                `voided_payment_ids` TEXT NULL,
                `accepted_amount` BIGINT NULL,
                `accepted_currency` VARCHAR(3) NULL,
                `environment` VARCHAR(32) NOT NULL DEFAULT \'\',
                `closed_settled_at` DATETIME NULL,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_pay_com_order`),
                UNIQUE KEY `id_order` (`id_order`),
                KEY `session_id` (`session_id`),
                KEY `return_token_hash` (`return_token_hash`),
                KEY `reference` (`reference`),
                KEY `payment_id` (`payment_id`),
                KEY `capture_charge_id` (`capture_charge_id`),
                KEY `id_cart` (`id_cart`),
                KEY `state_date` (`payment_state`, `date_add`)',
            'pay_com_held_mail' => '
                `id_pay_com_held_mail` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_order` INT UNSIGNED NOT NULL,
                `payload` MEDIUMTEXT NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_pay_com_held_mail`),
                KEY `id_order` (`id_order`)',
            'pay_com_cart_session' => '
                `slot` VARCHAR(16) NOT NULL,
                `owner` VARCHAR(64) NOT NULL,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_cart` INT UNSIGNED NOT NULL DEFAULT 0,
                `session_id` VARCHAR(64) NOT NULL,
                `client_secret` TEXT NOT NULL,
                `return_token` TEXT NOT NULL,
                `amount` BIGINT NOT NULL,
                `currency` VARCHAR(3) NOT NULL,
                `customer_reference` VARCHAR(64) NOT NULL,
                `save_card` VARCHAR(16) NOT NULL,
                `environment` VARCHAR(32) NOT NULL,
                `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`slot`, `owner`),
                KEY `session_id` (`session_id`)',
            'pay_com_cart_restore' => '
                `id_cart` INT UNSIGNED NOT NULL,
                `id_order_origin` INT UNSIGNED NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_cart`),
                KEY `id_order_origin` (`id_order_origin`)',
            'pay_com_webhook_event' => '
                `id_pay_com_webhook_event` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `event_id` VARCHAR(64) NOT NULL,
                `type` VARCHAR(64) NOT NULL,
                `session_id` VARCHAR(64) NULL,
                `reference` VARCHAR(128) NULL,
                `order_id` VARCHAR(32) NULL,
                `charge_id` VARCHAR(64) NULL,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `status` VARCHAR(16) NOT NULL,
                `process_after` DATETIME NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_pay_com_webhook_event`),
                UNIQUE KEY `event_id` (`event_id`),
                KEY `due` (`status`, `process_after`)',
            'pay_com_customer' => '
                `id_customer` INT UNSIGNED NOT NULL,
                `customer_reference` VARCHAR(64) NOT NULL,
                `cards_synced_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_customer`),
                UNIQUE KEY `customer_reference` (`customer_reference`)',
            'pay_com_card' => '
                `id_pay_com_card` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_customer` INT UNSIGNED NOT NULL,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
                `customer_reference` VARCHAR(64) NOT NULL,
                `payment_method_id` VARCHAR(64) NOT NULL,
                `public_id` CHAR(32) NOT NULL,
                `brand` VARCHAR(32) NOT NULL DEFAULT \'\',
                `last4` VARCHAR(4) NOT NULL DEFAULT \'\',
                `exp_month` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `exp_year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `environment` VARCHAR(32) NOT NULL,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_pay_com_card`),
                UNIQUE KEY `public_id` (`public_id`),
                UNIQUE KEY `customer_card` (`id_customer`, `payment_method_id`, `environment`),
                KEY `customer` (`id_customer`, `environment`, `active`)',
            'pay_com_refund' => '
                `refund_id` VARCHAR(64) NOT NULL,
                `id_order` INT UNSIGNED NOT NULL,
                `id_order_slip` INT UNSIGNED NOT NULL DEFAULT 0,
                `charge_id` VARCHAR(64) NOT NULL DEFAULT \'\',
                `status` VARCHAR(16) NOT NULL DEFAULT \'\',
                `amount` BIGINT NOT NULL,
                `currency` VARCHAR(3) NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`refund_id`),
                KEY `id_order` (`id_order`),
                KEY `id_order_slip` (`id_order_slip`)',
            'pay_com_rate_limit' => '
                `bucket` CHAR(64) NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                `window_ends` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`bucket`)',
        ];
    }
}
