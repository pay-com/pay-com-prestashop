<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A row of pay_com_order: one Pay.com payment for one PrestaShop order reference (an order, or the
 * orders PrestaShop split one cart into by carrier, which share their reference), keyed by the
 * first order's id.
 */
final class PaymentLink
{
    public const STATE_PENDING = 'pending';
    public const STATE_PAID = 'paid';
    public const STATE_AUTHORIZED = 'authorized';
    public const STATE_PROCESSING = 'processing';
    public const STATE_REVIEW = 'review';
    public const STATE_FAILED = 'failed';
    public const STATE_CANCELLED = 'cancelled';

    /** States that hold money. */
    public const HOLDING = [self::STATE_PAID, self::STATE_AUTHORIZED, self::STATE_PROCESSING];

    /** @var int|null */
    public $id;

    /** @var int */
    public $orderId = 0;

    /** @var int */
    public $cartId = 0;

    /** @var int */
    public $shopId = 0;

    /** @var int */
    public $customerId = 0;

    /** @var string PrestaShop's order reference */
    public $orderReference = '';

    /** @var string the session's reference: the prefix and the order reference */
    public $reference = '';

    /** @var string|null */
    public $sessionId;

    /** @var string|null sha256 of the return URL's one-time token */
    public $returnTokenHash;

    /** @var string|null */
    public $customerReference;

    /** @var string */
    public $paymentState = self::STATE_PENDING;

    /** @var string|null chrg_… or hld_… */
    public $paymentId;

    /** @var string|null chrg_… or hld_… held for review; kept once the merchant accepts a disputed one */
    public $reviewPaymentId;

    /** @var string|null the charge a captured hold became */
    public $captureChargeId;

    /**
     * @var string|null when a payment on the open session was first seen waiting for its funds (a bank
     *                  payment can take days); null once it is decided
     */
    public $inProgressSince;

    /** @var string[] */
    public $voidedPaymentIds = [];

    /** @var int|null what the merchant accepted in review, in minor units */
    public $acceptedAmount;

    /** @var string|null */
    public $acceptedCurrency;

    /** @var string "production:sandbox": where the session was made */
    public $environment = '';

    /** @var string|null when a cancelled order's session was last seen settled */
    public $closedSettledAt;

    /** @var string|null */
    public $dateAdd;

    public function hasSession(): bool
    {
        return $this->sessionId !== null && $this->sessionId !== '';
    }

    public function holdsPayment(): bool
    {
        return \in_array($this->paymentState, self::HOLDING, true);
    }

    /** The charge refunds go through: a captured hold's capture, or the charge itself. */
    public function refundableCharge(): ?string
    {
        if ($this->captureChargeId !== null && strpos($this->captureChargeId, 'chrg_') === 0) {
            return $this->captureChargeId;
        }

        return $this->paymentId !== null && strpos($this->paymentId, 'chrg_') === 0 ? $this->paymentId : null;
    }
}
