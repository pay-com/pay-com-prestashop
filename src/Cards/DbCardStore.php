<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cards;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * pay_com_card, and when each customer's cards were last checked with Pay.com (pay_com_customer).
 *
 * @phpstan-import-type Card from CardStore
 */
final class DbCardStore implements CardStore
{
    private const TABLE = 'pay_com_card';

    public function add(array $card): void
    {
        $db = \Db::getInstance();
        $existing = (int) $db->getValue(
            'SELECT id_pay_com_card FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_customer = ' . (int) $card['customer_id']
            . ' AND payment_method_id = \'' . pSQL($card['payment_method_id']) . '\' AND environment = \'' . pSQL($card['environment']) . '\''
        );
        if ($existing > 0) {
            // The same card, saved again: it shows again, once.
            $db->update(self::TABLE, ['active' => 1], 'id_pay_com_card = ' . $existing);

            return;
        }
        $db->insert(self::TABLE, [
            'id_customer' => (int) $card['customer_id'],
            'id_shop' => (int) $card['shop_id'],
            'customer_reference' => pSQL($card['customer_reference']),
            'payment_method_id' => pSQL($card['payment_method_id']),
            'public_id' => pSQL($card['public_id']),
            'brand' => pSQL(substr($card['brand'], 0, 32)),
            'last4' => pSQL($card['last4']),
            'exp_month' => (int) $card['exp_month'],
            'exp_year' => (int) $card['exp_year'],
            'environment' => pSQL($card['environment']),
            'active' => 1,
            'date_add' => date('Y-m-d H:i:s'),
        ], false, true, \Db::INSERT_IGNORE);
    }

    public function byPublicId(string $publicId): ?array
    {
        $row = \Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE public_id = \'' . pSQL($publicId) . '\'');

        return \is_array($row) && $row !== [] && hash_equals((string) $row['public_id'], $publicId) ? self::hydrate($row) : null;
    }

    public function forCustomer(int $customerId, string $environment): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_customer = ' . (int) $customerId
            . ' AND environment = \'' . pSQL($environment) . '\' AND active = 1 ORDER BY id_pay_com_card DESC'
        );

        return array_map([self::class, 'hydrate'], \is_array($rows) ? $rows : []);
    }

    public function deactivate(int $id): void
    {
        \Db::getInstance()->update(self::TABLE, ['active' => 0], 'id_pay_com_card = ' . (int) $id);
    }

    public function syncDue(int $customerId, string $environment, int $every): bool
    {
        $last = (int) \Db::getInstance()->getValue('SELECT cards_synced_at FROM `' . _DB_PREFIX_ . 'pay_com_customer` WHERE id_customer = ' . (int) $customerId);

        return $last + $every <= time();
    }

    public function synced(int $customerId, string $environment): void
    {
        \Db::getInstance()->update('pay_com_customer', ['cards_synced_at' => time()], 'id_customer = ' . (int) $customerId);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Card
     */
    private static function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id_pay_com_card'],
            'customer_id' => (int) $row['id_customer'],
            'payment_method_id' => (string) $row['payment_method_id'],
            'public_id' => (string) $row['public_id'],
            'brand' => (string) $row['brand'],
            'last4' => (string) $row['last4'],
            'exp_month' => (int) $row['exp_month'],
            'exp_year' => (int) $row['exp_year'],
            'environment' => (string) $row['environment'],
            'active' => (bool) $row['active'],
        ];
    }
}
