<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Order\OrderView;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The pm_… of a saved card the order's customer may pay with (Cards\SavedCards). */
interface SavedSource
{
    /** null when the card isn't the customer's, active, Pay.com's, or of this environment */
    public function sourceFor(string $publicId, OrderView $order): ?string;
}
