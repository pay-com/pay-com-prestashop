<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The refunds the module knows (pay_com_refund): each credit slip's, a denied payment's, and the
 * dashboard's it noted.
 *
 * @phpstan-type Refund array{refund_id: string, order_id: int, slip_id: int, charge_id: string, status: string, amount: int, currency: string, date_add: string}
 */
interface Refunds
{
    /** Pay.com made it. */
    public const DONE = 'succeeded';
    /** Pay.com took it, but it hasn't gone through at the bank: it can still fail. */
    public const PENDING = 'pending';
    /** Pay.com didn't answer: the cron asks again. Kept as "slip-<credit slip>" until it does. */
    public const UNANSWERED = 'unanswered';
    /** Pay.com can't say whether it was made: a person has to look. Kept as "slip-<credit slip>" too. */
    public const UNKNOWN = 'unknown';
    /** The customer didn't get the money. */
    public const FAILED = 'failed';
    /** It failed, and was then made in Pay.com's dashboard. */
    public const REPLACED = 'replaced';

    /**
     * @return Refund|null null when the module doesn't know it
     */
    public function find(string $refundId): ?array;

    /**
     * Keeps a refund. One known already (its event came first) keeps its status and gets the credit slip.
     */
    public function remember(string $refundId, int $orderId, int $slipId, int $amount, string $currency, string $chargeId = '', string $status = self::DONE): void;

    public function setStatus(string $refundId, string $status): void;

    /** Forgets an unanswered refund: Pay.com answered, and it is kept under its own id. */
    public function forget(string $refundId): void;

    /** The refund made or tried for a credit slip, if any. */
    public function forSlip(int $slipId): ?string;

    public function linkSlip(string $refundId, int $slipId): void;

    /** A refund of the order made in Pay.com's dashboard for this amount, not yet on a credit slip. */
    public function withoutSlip(int $orderId, int $amount, string $currency): ?string;

    /**
     * @return Refund|null a refund of this charge and amount that failed, or that nobody knows was made
     */
    public function failedOf(string $chargeId, int $amount, string $currency): ?array;

    /**
     * @param int[] $orderIds
     *
     * @return Refund[] those the merchant has to look at: failed, or unknown
     */
    public function toCheck(array $orderIds): array;

    /**
     * @return Refund[] the pending and unanswered ones of the last $days days, oldest first
     */
    public function open(int $days): array;
}
