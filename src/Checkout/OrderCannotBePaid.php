<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The order can't be paid now; the message is for the shopper. */
final class OrderCannotBePaid extends \RuntimeException
{
    public const IN_PROGRESS = 'Your payment is still being processed. You don\'t need to pay again; we\'ll confirm your order when it clears.';
    public const NO_ANSWER = 'Pay.com didn\'t answer. Please try again in a moment.';
}
