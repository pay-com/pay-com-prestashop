<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The PrestaShop operations on orders the module needs, behind one interface so the payment logic
 * is tested without a shop (PsOrderBackend in a shop).
 */
interface OrderBackend
{
    public function load(int $orderId): ?OrderView;

    /**
     * The orders sharing $order's reference (PrestaShop splits a cart by carrier), first one first.
     *
     * @return OrderView[]
     */
    public function group(OrderView $order): array;

    /** PrestaShop's flags of a state: paid, logable, shipped, invoice. */
    public function stateIs(int $stateId, string $flag): bool;

    /**
     * Moves the order to $stateId through OrderHistory (stock, invoice, emails, hooks), unless it is
     * there already.
     *
     * @param bool $email false: without the email the state sends the customer
     */
    public function changeState(int $orderId, int $stateId, bool $email = true): void;

    /**
     * Records a payment for the order's reference (OrderPayment) before the state that invoices it,
     * so PrestaShop's invoice takes it instead of adding one of its own.
     *
     * @param array{brand?: string, last4?: string, exp?: string, holder?: string} $card
     */
    public function addPayment(int $orderId, string $amount, string $transactionId, array $card): void;

    /** Whether the order's reference has a payment with this transaction id. */
    public function hasPayment(int $orderId, string $transactionId): bool;

    /** The newest payment recorded in the shop, for dropPaymentsAfter(). */
    public function lastPayment(): int;

    /**
     * Drops the payments PrestaShop made up for the order since $lastPayment: entering a paid state, it
     * records whatever is left to pay as paid, without a transaction id.
     */
    public function dropPaymentsAfter(int $orderId, int $lastPayment): void;

    /** A note on the order page, for the merchant only (a private message). */
    public function addNote(int $orderId, string $note): void;
}
