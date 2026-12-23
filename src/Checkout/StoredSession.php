<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** A payment session shown to a shopper for a cart (pay_com_cart_session). */
final class StoredSession
{
    /** @var string */
    public $sessionId;

    /** @var string */
    public $clientSecret;

    /** @var string the return URL's one-time token; the order keeps only its hash */
    public $returnToken;

    /** @var int */
    public $shopId;

    /** @var int */
    public $cartId;

    /** @var int minor units */
    public $amount;

    /** @var string */
    public $currency;

    /** @var string */
    public $customerReference;

    /** @var string */
    public $saveCard;

    /** @var string "production:sandbox" */
    public $environment;

    /** @var int|null Unix time it was made; null when it isn't known (then it is never shown again) */
    public $createdAt;

    public function __construct(
        string $sessionId,
        string $clientSecret,
        string $returnToken,
        int $shopId,
        int $cartId,
        int $amount,
        string $currency,
        string $customerReference,
        string $saveCard,
        string $environment,
        ?int $createdAt = null,
    ) {
        $this->sessionId = $sessionId;
        $this->clientSecret = $clientSecret;
        $this->returnToken = $returnToken;
        $this->shopId = $shopId;
        $this->cartId = $cartId;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->customerReference = $customerReference;
        $this->saveCard = $saveCard;
        $this->environment = $environment;
        $this->createdAt = $createdAt;
    }
}
