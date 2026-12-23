<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class DbCartRestores implements CartRestores
{
    private const TABLE = 'pay_com_cart_restore';

    public function record(int $newCartId, int $fromOrderId): void
    {
        \Db::getInstance()->insert(self::TABLE, [
            'id_cart' => $newCartId,
            'id_order_origin' => $fromOrderId,
            'date_add' => date('Y-m-d H:i:s'),
        ], false, true, \Db::REPLACE);
    }

    /** @return int[] */
    public function origins(int $cartId): array
    {
        $origins = [];
        $seen = [];
        for ($depth = 0; $depth < 10 && $cartId > 0 && !isset($seen[$cartId]); ++$depth) {
            $seen[$cartId] = true;
            $orderId = (int) \Db::getInstance()->getValue(
                'SELECT id_order_origin FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_cart = ' . (int) $cartId
            );
            if ($orderId <= 0) {
                break;
            }
            $origins[] = $orderId;
            $cartId = (int) \Db::getInstance()->getValue('SELECT id_cart FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $orderId);
        }

        return $origins;
    }

    public function placedAgain(int $orderId): bool
    {
        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . self::TABLE . '` r INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.id_cart = r.id_cart'
            . ' WHERE r.id_order_origin = ' . (int) $orderId
        );
    }
}
