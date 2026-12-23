<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\PaymentActions;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Api\UnknownOutcomeException;
use PayCom\PrestaShop\Vendor\Commerce\Model\PaymentSession;
use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Vendor\Commerce\Support\Redact;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\NotConfigured;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What the merchant does to a Pay.com payment from the order page: capture or void an
 * authorization, accept or deny a payment held for review, and check the payment with Pay.com
 * again. Each reads the payment from the API under the order's finalize lock first; nothing comes
 * from the browser. (A credit slip's refund is SlipRefunds'.)
 */
class OrderActions
{
    /** The merchant cancelled an order in review: Deny, without cancelling the order again. */
    public const DENY_CANCELLED = 'deny_cancelled';

    /** @var ClientFactory */
    private $clients;

    /** @var Settlement */
    private $settlement;

    /** @var LinkRepository */
    private $links;

    /** @var OrderBackend */
    private $orders;

    /** @var OrderStates */
    private $states;

    /** @var Refunds */
    private $refunds;

    /** @var SlipRefunds */
    private $slips;

    /** @var Logger */
    private $logger;

    public function __construct(
        ClientFactory $clients,
        Settlement $settlement,
        LinkRepository $links,
        OrderBackend $orders,
        OrderStates $states,
        Refunds $refunds,
        SlipRefunds $slips,
        Logger $logger,
    ) {
        $this->clients = $clients;
        $this->settlement = $settlement;
        $this->links = $links;
        $this->orders = $orders;
        $this->states = $states;
        $this->refunds = $refunds;
        $this->slips = $slips;
        $this->logger = $logger;
    }

    /**
     * A button of the order page's Pay.com block. Whatever goes wrong comes back as a notice: the
     * merchant sees why on the order, never PrestaShop's error page.
     *
     * @param string $action capture, void, accept, deny; anything else checks the payment again
     *
     * @return array{type: string, message: string}
     */
    public function run(string $action, int $orderId): array
    {
        try {
            $primary = $this->primaryOf($orderId);
            switch ($action) {
                case 'capture':
                    return $this->capture($primary);
                case 'void':
                    return $this->void($primary);
                case 'accept':
                    return $this->accept($primary);
                case 'deny':
                    return $this->deny($primary);
                case self::DENY_CANCELLED:
                    return $this->deny($primary, false);
                default:
                    return $this->refresh($primary);
            }
        } catch (LockNotAcquired $e) {
            return self::notice('error', 'This payment is being updated right now. Try again in a moment.');
        } catch (\Exception $e) {
            $this->logger->error('Pay.com order action failed', ['order_id' => $orderId, 'action' => $action, 'error' => \get_class($e)]);

            return self::notice('error', self::why($e));
        }
    }

    /**
     * Captures the order's hold (its whole amount: Pay.com captures a hold once) and records the
     * charge it became, then settles the order from the API.
     *
     * @return array{type: string, message: string}
     */
    public function capture(int $orderId): array
    {
        return $this->settlement->locked($orderId, function () use ($orderId): array {
            $link = $this->links->find($orderId);
            if ($link === null || $link->paymentState !== PaymentLink::STATE_AUTHORIZED || strpos((string) $link->paymentId, 'hld_') !== 0) {
                return self::notice('error', 'This order has no Pay.com authorization to capture.');
            }
            try {
                $charge = $this->captureHold($link);
            } catch (CaptureFailed $e) {
                if ($e->refused) {
                    $this->orders->addNote($orderId, $e->getMessage());
                }

                return self::notice('error', $e->getMessage());
            }
            $this->settlement->settle($orderId, 'admin');

            return self::notice('success', sprintf('Payment captured (%s).', $charge));
        });
    }

    /**
     * The hold's capture, for the order page and for shipping: the charge it became is kept on the
     * link before anything else, so refunds and refund events find it.
     *
     * @throws CaptureFailed
     */
    public function captureHold(PaymentLink $link): string
    {
        $holdId = (string) $link->paymentId;
        try {
            $charge = (new PaymentActions($this->clients->forLink($link)))->capture($holdId, null, 'capture-' . $holdId);
        } catch (ApiException|TransportException|NotConfigured $e) {
            if ($e instanceof UnknownOutcomeException) {
                throw new CaptureFailed(self::why($e), false);
            }
            if (self::undecided($e)) {
                throw new CaptureFailed('Pay.com did not answer the capture. Try again in a moment: the payment is never captured twice.', false);
            }
            throw new CaptureFailed(sprintf('Pay.com could not capture %s: %s', $holdId, self::why($e)), true);
        }
        $chargeId = isset($charge['id']) && \is_string($charge['id']) && strpos($charge['id'], 'chrg_') === 0 ? $charge['id'] : null;
        $link->captureChargeId = $chargeId ?? $link->captureChargeId;
        $this->links->save($link);
        $this->logger->info('Captured a Pay.com hold', ['order_id' => $link->orderId]);

        return $chargeId ?? $holdId;
    }

    /**
     * Cancels the authorization, then the order.
     *
     * @return array{type: string, message: string}
     */
    public function void(int $orderId): array
    {
        return $this->settlement->locked($orderId, function () use ($orderId): array {
            $link = $this->links->find($orderId);
            if ($link === null || $link->paymentState !== PaymentLink::STATE_AUTHORIZED || strpos((string) $link->paymentId, 'hld_') !== 0) {
                return self::notice('error', 'This order has no Pay.com authorization to void.');
            }
            try {
                (new PaymentActions($this->clients->forLink($link)))->cancel((string) $link->paymentId, 'cancel-' . $link->paymentId);
            } catch (ApiException|TransportException|NotConfigured $e) {
                return self::notice('error', sprintf('The authorization was not released. %s', self::why($e)));
            }
            $link->voidedPaymentIds[] = (string) $link->paymentId;
            $link->paymentState = PaymentLink::STATE_CANCELLED;
            $this->links->save($link);
            $this->cancelGroup($orderId);
            $this->orders->addNote($orderId, sprintf('Authorization %s released; the order is cancelled.', $link->paymentId));

            return self::notice('success', 'The authorization was released and the order cancelled.');
        });
    }

    /**
     * Takes a payment held for review as it is: a charge pays the order (for the amount actually
     * charged, which later checks then expect), an open hold authorizes it. Refuses one that was
     * refunded, failed or released, or whose funds are still pending.
     *
     * @return array{type: string, message: string}
     */
    public function accept(int $orderId): array
    {
        return $this->settlement->locked($orderId, function () use ($orderId): array {
            [$link, $session, $payment] = $this->reviewed($orderId);
            if ($payment === null) {
                return self::notice('error', 'This order has no Pay.com payment to accept.');
            }
            $status = (string) ($payment['status'] ?? '');
            if (!empty($payment['refunded']) || (int) ($payment['amount_refunded'] ?? 0) > 0) {
                return self::notice('error', 'The payment was refunded at Pay.com: there is nothing to accept. Deny it instead.');
            }
            $isHold = strpos((string) ($payment['id'] ?? ''), 'hld_') === 0;
            if (!\in_array($status, $isHold ? ['requires_capture', 'succeeded'] : ['succeeded', 'succeeded_partially', 'pending'], true)) {
                return self::notice('error', sprintf('The payment is %s at Pay.com: it can\'t be accepted.', $status !== '' ? $status : 'not complete'));
            }
            // A captured hold may have been captured for less than it held.
            $link->acceptedAmount = (int) (($isHold ? PaymentReader::captured($payment)[1] : null) ?? $payment['amount'] ?? $session?->amount);
            $link->acceptedCurrency = strtolower((string) ($payment['currency'] ?? $session?->currency));
            // Out of review, so the gateway settles it as it would a new payment, at the accepted amount.
            $link->paymentState = PaymentLink::STATE_PENDING;
            $this->links->save($link);
            $order = $this->orders->load($orderId);
            // An order that was paid, shipped too, and disputed since stays where it is.
            if ($order === null || !$this->orders->stateIs($order->stateId, 'paid')) {
                $this->orders->changeState($orderId, $this->states->awaiting());
            }
            $snapshot = $this->settlement->gateway()->snapshot($orderId);
            if ($isHold && $status === 'requires_capture') {
                $this->settlement->gateway()->markAuthorized($snapshot, (string) $payment['id'], $session);
            } elseif ($status === 'pending') {
                $this->settlement->gateway()->markProcessing($snapshot, (string) $payment['id'], $session);
            } else {
                $this->settlement->gateway()->markPaid($snapshot, (string) $payment['id'], $session);
            }
            $link = $this->links->forOrder($orderId);
            if (!empty($payment['disputed'])) {
                // The merchant knows of the dispute: the next check doesn't hold the order for it again.
                // One opened later still does.
                $link->reviewPaymentId = (string) $payment['id'];
                $this->links->save($link);
            }
            $this->orders->addNote($orderId, sprintf(
                'The payment of %s %s was accepted after review.',
                Money::fromMinorUnits((int) $link->acceptedAmount, (string) $link->acceptedCurrency),
                strtoupper((string) $link->acceptedCurrency)
            ));

            return self::notice('success', 'Payment accepted.');
        });
    }

    /**
     * Gives a payment held for review back (refund, or release the hold; never twice), then cancels
     * the order. If Pay.com refuses, the order stays in review.
     *
     * @return array{type: string, message: string}
     */
    public function deny(int $orderId, bool $cancel = true): array
    {
        return $this->settlement->locked($orderId, function () use ($orderId, $cancel): array {
            [$link, , $payment] = $this->reviewed($orderId);
            if ($payment === null) {
                return self::notice('error', 'This order has no Pay.com payment to deny.');
            }
            $paymentId = (string) $payment['id'];
            $pending = false;
            try {
                if (!\in_array($paymentId, $link->voidedPaymentIds, true)) {
                    $pending = $this->giveBack($link, $payment);
                    if (!\in_array($paymentId, $link->voidedPaymentIds, true)) {
                        $link->voidedPaymentIds[] = $paymentId;
                    }
                }
            } catch (ApiException|TransportException|NotConfigured $e) {
                $why = self::why($e);
                if (!self::undecided($e)) {
                    $this->orders->addNote($orderId, sprintf('Deny failed: %s The payment stays in review.', $why));
                }

                return self::notice('error', sprintf('The payment was not given back. %s', $why));
            }
            $link->paymentState = PaymentLink::STATE_CANCELLED;
            $link->reviewPaymentId = null;
            $this->links->save($link);
            if ($cancel) {
                $this->cancelGroup($orderId);
            }
            $this->orders->addNote($orderId, $pending
                ? sprintf('Payment %s denied; the order is cancelled. Refund pending at the bank.', $paymentId)
                : sprintf('Payment %s denied and given back; the order is cancelled.', $paymentId));

            return self::notice('success', 'Payment denied: it was given back and the order cancelled.');
        });
    }

    /**
     * @return array{type: string, message: string}
     */
    public function refresh(int $orderId): array
    {
        $result = $this->settlement->settle($orderId, 'admin');
        $order = $this->orders->load($orderId);
        // Refunds Pay.com hasn't decided, or didn't answer.
        $this->slips->followUp(array_map(static function (OrderView $member): int {
            return $member->id;
        }, $order !== null ? $this->orders->group($order) : []));

        return self::notice('info', sprintf('Checked with Pay.com: %s', $result->message));
    }

    /** The order whose link a split order's payment is on. */
    public function primaryOf(int $orderId): int
    {
        $order = $this->orders->load($orderId);
        if ($order === null) {
            return $orderId;
        }
        $group = $this->orders->group($order);

        return $group !== [] ? $group[0]->id : $orderId;
    }

    /**
     * The order held for review, its session and its charge or hold, from the API.
     *
     * @return array{0: PaymentLink, 1: PaymentSession|null, 2: array<string, mixed>|null}
     */
    private function reviewed(int $orderId): array
    {
        $link = $this->links->forOrder($orderId);
        if ($link->paymentState !== PaymentLink::STATE_REVIEW || !$link->hasSession()) {
            return [$link, null, null];
        }
        $client = $this->clients->forLink($link);
        $session = $client->getPaymentSession((string) $link->sessionId);
        $paymentId = $link->reviewPaymentId ?? $session->paymentId();
        if ($paymentId === null) {
            return [$link, null, null];
        }
        $payment = strpos($paymentId, 'hld_') === 0 ? $client->getHold($paymentId) : $client->getCharge($paymentId);
        $payment['id'] = $payment['id'] ?? $paymentId;

        // The payment can be one on a session the order had before.
        return [$link, \in_array($paymentId, [$session->chargeId, $session->holdId], true) ? $session : null, $payment];
    }

    private function cancelGroup(int $orderId): void
    {
        $order = $this->orders->load($orderId);
        if ($order === null) {
            return;
        }
        $link = $this->links->forOrder($orderId);
        foreach ($this->orders->group($order) as $member) {
            if ($this->settlement->gateway()->ownsState($member, $link)) {
                $this->orders->changeState($member->id, $this->states->cancelled());
            }
        }
    }

    /**
     * Releases a hold, or refunds the charge (the one a captured hold became).
     *
     * @param array<string, mixed> $payment the charge or hold, from the API
     *
     * @return bool whether the refund is still pending at the bank
     */
    private function giveBack(PaymentLink $link, array $payment): bool
    {
        $actions = new PaymentActions($this->clients->forLink($link));
        $id = (string) $payment['id'];
        if (strpos($id, 'hld_') === 0) {
            if ((string) ($payment['status'] ?? '') === 'requires_capture') {
                $actions->cancel($id, 'void-' . $id);

                return false;
            }
            $id = (string) PaymentReader::captured($payment)[0];
            if ($id === '' && ($payment['status'] ?? '') === 'succeeded') {
                throw new ApiException(200, null, null, 'Pay.com does not say which charge the captured payment became. Refund it in the Pay.com dashboard.');
            }
        }
        if ($id === '' || !empty($payment['refunded'])) {
            return false;
        }
        $refund = $actions->refund($id, null, 'deny-' . $link->reference, 'void-' . $id, [
            'order_id' => (string) $link->orderId,
            'reason' => 'denied_in_review',
        ]);
        $link->voidedPaymentIds[] = $id;
        $pending = PaymentActions::isPending($refund);
        if (isset($refund['id'], $refund['amount'])) {
            // Kept, so the cron sees whether it goes through.
            $this->refunds->remember((string) $refund['id'], $link->orderId, 0, (int) $refund['amount'], strtolower((string) ($refund['currency'] ?? '')), $id, $pending ? Refunds::PENDING : Refunds::DONE);
        }

        return $pending;
    }

    /** Pay.com didn't say whether it did it: never a failure to note on the order. */
    private static function undecided(\Exception $e): bool
    {
        return $e instanceof TransportException || ($e instanceof ApiException && $e->isSameKeyRetryable());
    }

    /** Why Pay.com didn't do it, for the merchant. */
    private static function why(\Exception $e): string
    {
        if ($e instanceof UnknownOutcomeException) {
            return $e->getMessage();
        }
        if (self::undecided($e)) {
            return 'Pay.com did not answer. Try again in a moment.';
        }
        if ($e instanceof ApiException) {
            return rtrim(Redact::text($e->getMessage()), '.') . '.';
        }

        return $e instanceof NotConfigured
            ? 'This shop has no Pay.com key for the environment this payment was made in.'
            : 'Something went wrong. Try again in a moment.';
    }

    /**
     * @return array{type: string, message: string}
     */
    private static function notice(string $type, string $message): array
    {
        return ['type' => $type, 'message' => $message];
    }
}
