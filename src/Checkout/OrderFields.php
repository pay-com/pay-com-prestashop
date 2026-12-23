<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Order\OrderView;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What a session is told about its order besides the amount: billing details and shipping (for
 * Pay.com's risk checks), the shop's address. PsOrderFields reads PrestaShop's addresses.
 */
interface OrderFields
{
    /**
     * @return array<string, mixed> billing_details and shipping, as the API takes them
     */
    public function customerDetails(OrderView $order): array;

    public function siteUrl(int $shopId): string;

    /** Where the shopper comes back after paying: the return controller, with the one-time token. */
    public function returnUrl(string $token, int $shopId): string;
}
