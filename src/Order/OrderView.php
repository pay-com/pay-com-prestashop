<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** What the module reads of a PrestaShop order. */
final class OrderView
{
    /** @var int */
    public $id;

    /** @var string */
    public $reference;

    /** @var int */
    public $shopId;

    /** @var int */
    public $shopGroupId;

    /** @var int */
    public $cartId;

    /** @var int */
    public $customerId;

    /** @var bool */
    public $guest;

    /** @var string lower-case ISO 4217 */
    public $currency;

    /** @var string total paid tax included, as PrestaShop stores it ("12.300000") */
    public $total;

    /** @var int */
    public $stateId;

    /** @var string */
    public $module;

    /** @var string */
    public $secureKey;

    public function __construct(
        int $id,
        string $reference,
        int $shopId,
        int $shopGroupId,
        int $cartId,
        int $customerId,
        bool $guest,
        string $currency,
        string $total,
        int $stateId,
        string $module,
        string $secureKey = '',
    ) {
        $this->id = $id;
        $this->reference = $reference;
        $this->shopId = $shopId;
        $this->shopGroupId = $shopGroupId;
        $this->cartId = $cartId;
        $this->customerId = $customerId;
        $this->guest = $guest;
        $this->currency = strtolower($currency);
        $this->total = $total;
        $this->stateId = $stateId;
        $this->module = $module;
        $this->secureKey = $secureKey;
    }
}
