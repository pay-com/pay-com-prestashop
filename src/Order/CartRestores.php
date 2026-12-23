<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Which carts were given back to a shopper from an unpaid order (PrestaShop never lets a cart be
 * ordered twice, so the shopper gets a copy, pay_com_cart_restore), so placing an order again from
 * the copy settles the earlier one first.
 */
interface CartRestores
{
    public function record(int $newCartId, int $fromOrderId): void;

    /**
     * The unpaid orders the cart was copied from, most recent first (a copy of a copy too).
     *
     * @return int[]
     */
    public function origins(int $cartId): array;

    /** Whether a copy of the order's cart was ordered again. */
    public function placedAgain(int $orderId): bool;
}
