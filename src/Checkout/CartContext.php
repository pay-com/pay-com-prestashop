<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Config\Scope;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The cart a session is for, and whose it is. */
final class CartContext
{
    /** @var int */
    public $cartId;

    /** @var Scope */
    public $scope;

    /** @var int minor units */
    public $amount;

    /** @var string lower-case ISO 4217 */
    public $currency;

    /** @var int 0 for a visitor without a customer yet */
    public $customerId;

    /** @var bool a registered (not guest) customer */
    public $registered;

    /** @var string */
    public $customerReference;

    public function __construct(int $cartId, Scope $scope, int $amount, string $currency, int $customerId, bool $registered, string $customerReference)
    {
        $this->cartId = $cartId;
        $this->scope = $scope;
        $this->amount = $amount;
        $this->currency = strtolower($currency);
        $this->customerId = $customerId;
        $this->registered = $registered;
        $this->customerReference = $customerReference;
    }

    public function shopId(): int
    {
        return (int) $this->scope->shopId;
    }
}
