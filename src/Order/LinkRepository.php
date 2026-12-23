<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

interface LinkRepository
{
    /** The order's link, or a new unsaved one. */
    public function forOrder(int $orderId): PaymentLink;

    public function find(int $orderId): ?PaymentLink;

    public function save(PaymentLink $link): void;

    public function findBySession(string $sessionId): ?PaymentLink;

    public function findByReference(string $reference): ?PaymentLink;

    public function findByReturnToken(string $token): ?PaymentLink;

    /** By the charge or hold it holds, or the charge its hold was captured as. */
    public function findByPayment(string $paymentId): ?PaymentLink;

    /** Marks the order as checked now, without writing the rest of a row another request may have changed. */
    public function touch(PaymentLink $link): void;

    /**
     * Orders the reconciler looks at, the one checked longest ago first: unpaid of the last
     * $pendingDays days, waiting for their funds of the last $fundsDays, authorized of the last
     * $authorizedDays, and cancelled or failed ones whose session hasn't been seen settled.
     *
     * @param int $checkedBefore only those last changed or checked before this time
     *
     * @return PaymentLink[]
     */
    public function reconcileCandidates(int $pendingDays, int $fundsDays, int $authorizedDays, int $checkedBefore, int $limit): array;
}
