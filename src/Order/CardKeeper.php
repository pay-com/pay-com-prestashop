<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Model\PaymentSession;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Keeps the card a paid session saved for its customer (Cards\SavedCards). */
interface CardKeeper
{
    /**
     * @param string $environment where the session was made (Settings::environmentKey()); '' is the shop's active one
     */
    public function keepFromSession(OrderView $order, PaymentSession $session, string $environment): void;
}
