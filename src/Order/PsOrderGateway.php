<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Model\PaymentSession;
use PayCom\PrestaShop\Vendor\Commerce\Order\LatePaymentPolicy;
use PayCom\PrestaShop\Vendor\Commerce\Order\OrderGateway;
use PayCom\PrestaShop\Vendor\Commerce\Order\OrderSnapshot;
use PayCom\PrestaShop\Vendor\Commerce\Order\OrderState;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * commerce-core's OrderGateway on PrestaShop orders: what each Finalizer decision does to the order
 * (README, "Order states"). The Finalizer calls it inside the order's lock.
 *
 * An order here is a payment group: the orders PrestaShop split one cart into share a reference and
 * one Pay.com session; the first one's id is the session's metadata.order_id, and the amount is
 * all of theirs.
 *
 * The module only moves an order out of a state it put it in (awaiting, its own four states, or
 * payment error for a reopened order). Once the merchant moved it on (preparation, shipped, a state
 * of their own), a later decision is recorded on the order's link and noted, and the state stays as
 * the merchant set it.
 */
class PsOrderGateway implements OrderGateway, LatePaymentPolicy
{
    /** @var OrderBackend */
    private $orders;

    /** @var LinkRepository */
    private $links;

    /** @var OrderStates */
    private $states;

    /** @var HeldMail */
    private $mail;

    /** @var CardKeeper|null */
    private $cards;

    /** @var CartRestores */
    private $restores;

    /** @var PaymentReader */
    private $payments;

    /** @var Logger */
    private $logger;

    public function __construct(
        OrderBackend $orders,
        LinkRepository $links,
        OrderStates $states,
        HeldMail $mail,
        CartRestores $restores,
        PaymentReader $payments,
        Logger $logger,
        ?CardKeeper $cards = null,
    ) {
        $this->orders = $orders;
        $this->links = $links;
        $this->states = $states;
        $this->mail = $mail;
        $this->restores = $restores;
        $this->payments = $payments;
        $this->logger = $logger;
        $this->cards = $cards;
    }

    public function setCardKeeper(CardKeeper $cards): void
    {
        $this->cards = $cards;
    }

    /**
     * @throws \RuntimeException when the order doesn't exist
     */
    public function snapshot(int $orderId): OrderSnapshot
    {
        $order = $this->orders->load($orderId);
        if ($order === null) {
            throw new \RuntimeException('Order not found.');
        }
        $link = $this->links->forOrder($order->id);
        $group = $this->orders->group($order);

        // A payment the merchant accepted in review is the order's amount from then on.
        $accepted = $link->acceptedAmount !== null && $link->acceptedCurrency !== null;

        return new OrderSnapshot(
            (string) $order->id,
            $link->reference !== '' ? $link->reference : $order->reference,
            $accepted ? (int) $link->acceptedAmount : self::amount($group),
            $accepted ? (string) $link->acceptedCurrency : $order->currency,
            $this->state($order, $link),
            $link->sessionId,
            $link->paymentId,
            $link->voidedPaymentIds,
            null,
            null,
            $link->customerReference,
            $link->reviewPaymentId
        );
    }

    public function reload(OrderSnapshot $order): OrderSnapshot
    {
        return $this->snapshot((int) $order->id);
    }

    /**
     * The order's total (all orders of its reference) in its currency's minor units.
     *
     * @param OrderView[] $group
     */
    public static function amount(array $group): int
    {
        $total = 0;
        foreach ($group as $order) {
            if ($order instanceof OrderView) {
                $total += Money::roundToMinorUnits($order->total, $order->currency);
            }
        }

        return $total;
    }

    public function state(OrderView $order, PaymentLink $link): string
    {
        $state = $order->stateId;
        if ($state === $this->states->cancelled()) {
            return OrderState::CANCELLED;
        }
        if ($state === $this->states->refunded()) {
            return OrderState::REFUNDED;
        }
        if ($state === $this->states->error()) {
            // Reopened by a late payment (latePayment()): settled from here.
            return $link->paymentState === PaymentLink::STATE_PENDING ? OrderState::PENDING : OrderState::FAILED;
        }
        if ($this->states->isAwaiting($state)) {
            return OrderState::PENDING;
        }
        if ($state === $this->states->authorized()) {
            return OrderState::AUTHORIZED;
        }
        if ($state === $this->states->processing()) {
            return OrderState::PROCESSING;
        }
        if ($state === $this->states->review()) {
            return OrderState::ON_HOLD;
        }
        if ($this->orders->stateIs($state, 'paid')) {
            // Moved on by the merchant (shipped, say) before its hold was captured or its funds
            // cleared, or held for a dispute after it was paid.
            switch ($link->paymentState) {
                case PaymentLink::STATE_AUTHORIZED:
                    return OrderState::AUTHORIZED;
                case PaymentLink::STATE_PROCESSING:
                    return OrderState::PROCESSING;
                case PaymentLink::STATE_REVIEW:
                    return OrderState::ON_HOLD;
                default:
                    return OrderState::PAID;
            }
        }
        switch ($link->paymentState) {
            case PaymentLink::STATE_PAID:
                return OrderState::PAID;
            case PaymentLink::STATE_AUTHORIZED:
                return OrderState::AUTHORIZED;
            case PaymentLink::STATE_PROCESSING:
                return OrderState::PROCESSING;
            case PaymentLink::STATE_REVIEW:
                return OrderState::ON_HOLD;
            case PaymentLink::STATE_FAILED:
                return OrderState::FAILED;
            case PaymentLink::STATE_CANCELLED:
                return OrderState::CANCELLED;
            default:
                return OrderState::PENDING;
        }
    }

    public function markPaid(OrderSnapshot $order, string $paymentId, ?PaymentSession $session): void
    {
        [$primary, $group, $link] = $this->load($order);
        $transaction = $paymentId;
        if (strpos($paymentId, 'hld_') === 0) {
            // A captured hold: refunds go through the charge the capture became.
            $link->paymentId = $paymentId;
            if ($link->captureChargeId === null) {
                $link->captureChargeId = $session !== null && $session->chargeId !== null && strpos($session->chargeId, 'chrg_') === 0
                    ? $session->chargeId
                    : $this->payments->captureOf($link);
            }
            $transaction = $link->captureChargeId ?? $paymentId;
        }
        $total = $link->acceptedAmount !== null && $link->acceptedCurrency === $primary->currency
            ? Money::fromMinorUnits($link->acceptedAmount, $primary->currency)
            : Money::fromMinorUnits(self::amount($group), $primary->currency);
        $this->orders->addPayment($primary->id, $total, $transaction, self::card($session));
        $lastPayment = $link->acceptedAmount !== null ? $this->orders->lastPayment() : null;
        $target = $primary->stateId === $this->states->backorderUnpaid() ? $this->states->backorderPaid() : $this->states->paid();
        foreach ($group as $member) {
            if ($this->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $target);
            }
        }
        if ($lastPayment !== null) {
            // Accepted for less than the order: PrestaShop's paid state records the rest as paid too.
            foreach ($group as $member) {
                $this->orders->dropPaymentsAfter($member->id, $lastPayment);
            }
        }
        $link->paymentId = $paymentId;
        $link->paymentState = PaymentLink::STATE_PAID;
        self::decided($link, $session);
        $this->links->save($link);
        $this->orders->addNote($primary->id, sprintf('Payment captured (%s).', $transaction));
        $this->confirmed($group, $primary, $session, $link);
    }

    public function markProcessing(OrderSnapshot $order, string $chargeId, ?PaymentSession $session): void
    {
        [$primary, $group, $link] = $this->load($order);
        foreach ($group as $member) {
            if ($this->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $this->states->processing());
            }
        }
        $link->paymentId = $chargeId;
        $link->paymentState = PaymentLink::STATE_PROCESSING;
        self::decided($link, $session);
        $this->links->save($link);
        $this->orders->addNote($primary->id, sprintf('Payment %s is waiting for the funds to clear. Do not ship yet.', $chargeId));
        $this->confirmed($group, $primary, $session, $link);
    }

    public function markAuthorized(OrderSnapshot $order, string $holdId, ?PaymentSession $session): void
    {
        [$primary, $group, $link] = $this->load($order);
        foreach ($group as $member) {
            if ($this->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $this->states->authorized());
            }
        }
        $link->paymentId = $holdId;
        $link->paymentState = PaymentLink::STATE_AUTHORIZED;
        self::decided($link, $session);
        $this->links->save($link);
        $this->orders->addNote($primary->id, sprintf('Payment authorized (%s). Capture it from this page, or when the order ships.', $holdId));
        $this->confirmed($group, $primary, $session, $link);
    }

    public function markFailed(OrderSnapshot $order, string $reason): void
    {
        [$primary, $group, $link] = $this->load($order);
        $wasHolding = \in_array($link->paymentState, [PaymentLink::STATE_AUTHORIZED, PaymentLink::STATE_PROCESSING], true);
        // An unpaid order failed: payment error (the cart is given back to the shopper). An
        // authorization or a pending charge that failed: cancelled.
        $target = $wasHolding ? $this->states->cancelled() : $this->states->error();
        // Nobody tried to pay: PrestaShop's "problem with your payment" email would only puzzle them.
        $email = $wasHolding || !$this->payments->ranOutOfTime($link);
        $moved = false;
        foreach ($group as $member) {
            if ($this->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $target, $email);
                $moved = true;
            }
        }
        $link->paymentState = $wasHolding ? PaymentLink::STATE_CANCELLED : PaymentLink::STATE_FAILED;
        self::decided($link, null);
        $this->links->save($link);
        foreach ($group as $member) {
            $this->mail->discard($member->id);
        }
        $this->orders->addNote($primary->id, $moved
            ? sprintf('Payment failed: %s', $reason)
            : sprintf('Payment failed: %s The order was moved on by hand, so its state was left as it is: check it before shipping.', $reason));
    }

    public function markNeedsReview(OrderSnapshot $order, string $reason, ?string $paymentId = null): void
    {
        [$primary, $group, $link] = $this->load($order);
        $inReview = $link->paymentState === PaymentLink::STATE_REVIEW;
        // Held for this payment already (versions before 1.0.0 didn't record which one): not noted again.
        $already = $link->reviewPaymentId === $paymentId || ($inReview && ($link->reviewPaymentId === null || $paymentId === null));
        $link->reviewPaymentId = $paymentId ?? $link->reviewPaymentId;
        foreach ($group as $member) {
            if ($this->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $this->states->review());
            }
        }
        $link->paymentState = PaymentLink::STATE_REVIEW;
        $this->links->save($link);
        if (!$already || !$inReview) {
            $this->orders->addNote($primary->id, $reason . ' Accept or deny the payment in the Pay.com block of this page.');
        }
        $this->logger->warning('Pay.com order held for review', ['order_id' => $primary->id]);
    }

    public function recordVoid(OrderSnapshot $order, string $paymentId, string $note): void
    {
        [$primary, , $link] = $this->load($order);
        if (!\in_array($paymentId, $link->voidedPaymentIds, true)) {
            $link->voidedPaymentIds[] = $paymentId;
        }
        $link->inProgressSince = null;
        $this->links->save($link);
        $this->orders->addNote($primary->id, $note);
    }

    public function addNote(OrderSnapshot $order, string $note): void
    {
        $this->orders->addNote((int) $order->id, $note);
    }

    public function recordCharge(OrderSnapshot $order, string $chargeId): void
    {
        // The module creates no charges server to server (no renewals on PrestaShop).
        $link = $this->links->forOrder((int) $order->id);
        $link->paymentId = $chargeId;
        $this->links->save($link);
    }

    /**
     * A payment completed on the order's own session after it failed. PrestaShop can move a
     * payment-error order back to paid (taking its stock again): the order is reopened, unless its
     * cart was given back to the shopper and placed again (then that order is the one to pay, and
     * this payment is refunded). A cancelled order (by the merchant, an expired authorization, a
     * replaced attempt) is never reopened.
     */
    public function latePayment(OrderSnapshot $order, string $paymentId): string
    {
        [$primary, , $link] = $this->load($order);
        if ($primary->stateId !== $this->states->error() || $this->restores->placedAgain($primary->id)) {
            return LatePaymentPolicy::VOID;
        }
        $link->paymentState = PaymentLink::STATE_PENDING;
        $this->links->save($link);
        $this->orders->addNote($primary->id, sprintf('Payment %s arrived after the payment failed: the order is reopened.', $paymentId));
        $this->logger->info('Pay.com late payment reopened a failed order', ['order_id' => $primary->id]);

        return LatePaymentPolicy::REOPEN;
    }

    /**
     * Whether the module may move this order: it is in a state the module put it in.
     */
    public function ownsState(OrderView $order, PaymentLink $link): bool
    {
        $state = $order->stateId;
        if ($this->states->isAwaiting($state) || \in_array($state, $this->states->own(), true)) {
            return true;
        }

        return $state === $this->states->error() && $link->paymentState === PaymentLink::STATE_PENDING;
    }

    /**
     * The payment is decided: nothing is in progress or waits for the merchant any more, and the
     * session it was made on, which can be one the order had before, is the order's.
     */
    private static function decided(PaymentLink $link, ?PaymentSession $session): void
    {
        $link->inProgressSince = null;
        $link->reviewPaymentId = null;
        if ($session !== null) {
            $link->sessionId = $session->id;
        }
    }

    /**
     * @return array{0: OrderView, 1: OrderView[], 2: PaymentLink}
     */
    private function load(OrderSnapshot $order): array
    {
        $primary = $this->orders->load((int) $order->id);
        if ($primary === null) {
            throw new \RuntimeException('Order not found.');
        }

        return [$primary, $this->orders->group($primary), $this->links->forOrder($primary->id)];
    }

    /**
     * The order holds money: its confirmation email goes out, and a card the customer chose to save
     * is kept.
     *
     * @param OrderView[] $group
     */
    private function confirmed(array $group, OrderView $primary, ?PaymentSession $session, PaymentLink $link): void
    {
        foreach ($group as $member) {
            $this->mail->release($member->id);
        }
        if ($this->cards !== null && $session !== null) {
            try {
                $this->cards->keepFromSession($primary, $session, $link->environment);
            } catch (\Exception $e) {
                $this->logger->warning('Could not keep the saved card', ['order_id' => $primary->id, 'error' => \get_class($e)]);
            }
        }
    }

    /**
     * @return array{brand?: string, last4?: string, exp?: string}
     */
    private static function card(?PaymentSession $session): array
    {
        $details = $session !== null && isset($session->raw['payment_method_details']) && \is_array($session->raw['payment_method_details'])
            ? $session->raw['payment_method_details']
            : [];
        $card = isset($details['card']) && \is_array($details['card']) ? $details['card'] : [];
        $exp = isset($card['exp_month'], $card['exp_year'])
            ? sprintf('%02d/%04d', (int) $card['exp_month'], (int) $card['exp_year'])
            : '';

        return array_filter([
            'brand' => isset($card['brand']) ? (string) $card['brand'] : (isset($details['type']) ? (string) $details['type'] : ''),
            'last4' => isset($card['last4']) && preg_match('/^\d{4}$/', (string) $card['last4']) ? (string) $card['last4'] : '',
            'exp' => $exp,
        ], static function (string $value): bool {
            return $value !== '';
        });
    }
}
