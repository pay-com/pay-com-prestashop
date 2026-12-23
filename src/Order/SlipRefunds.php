<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\PaymentActions;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Api\UnknownOutcomeException;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Redact;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\NotConfigured;
use PayCom\PrestaShop\Webhook\RefundNotes;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A credit slip's refund at Pay.com, through the order's charge (a captured hold's capture charge),
 * once per slip:
 *
 * - a refund of the same amount made in Pay.com's dashboard is linked to the slip, nothing is refunded
 *   again;
 * - never more than what is left of the charge;
 * - when Pay.com doesn't answer, the cron sends it again with the same key, for less than the day
 *   Pay.com remembers a key: never twice. After that it only looks for the refund;
 * - when Pay.com can't say whether it was made, the order says to look in the dashboard;
 * - one pending at the bank is asked about until it goes through or fails.
 *
 * @phpstan-import-type Refund from Refunds
 */
class SlipRefunds
{
    /** How long a pending refund is asked about. */
    private const PENDING_DAYS = 14;
    /** How long an unanswered one is sent again: Pay.com knows a key it was sent for 24 hours. */
    private const RETRY_SECONDS = 72000;

    /** @var ClientFactory */
    private $clients;

    /** @var LinkRepository */
    private $links;

    /** @var OrderBackend */
    private $orders;

    /** @var Refunds */
    private $refunds;

    /** @var PaymentReader */
    private $payments;

    /** @var RefundNotes */
    private $notes;

    /** @var Logger */
    private $logger;

    public function __construct(
        ClientFactory $clients,
        LinkRepository $links,
        OrderBackend $orders,
        Refunds $refunds,
        PaymentReader $payments,
        RefundNotes $notes,
        Logger $logger,
    ) {
        $this->clients = $clients;
        $this->links = $links;
        $this->orders = $orders;
        $this->refunds = $refunds;
        $this->payments = $payments;
        $this->notes = $notes;
        $this->logger = $logger;
    }

    /**
     * A failure is noted on the order (the slip stays): refund in Pay.com's dashboard then.
     *
     * @param int $primaryId the order whose link the payment is on (a split cart has several orders)
     */
    public function refund(int $orderId, int $primaryId, int $slipId, int $amount): void
    {
        $link = $this->links->find($primaryId);
        $order = $this->orders->load($orderId);
        if ($amount <= 0 || $link === null || $order === null || !$link->hasSession() || $this->refunds->forSlip($slipId) !== null) {
            return;
        }
        $made = $this->refunds->withoutSlip($link->orderId, $amount, $order->currency);
        if ($made !== null) {
            $this->refunds->linkSlip($made, $slipId);
            $this->orders->addNote($orderId, sprintf(
                'Credit slip %d records the refund of %s already made in Pay.com (%s): nothing was refunded again. To refund more, create another credit slip.',
                $slipId,
                RefundNotes::money($amount, $order->currency),
                $made
            ));

            return;
        }
        $charge = $link->refundableCharge();
        if ($charge === null && ($charge = $this->payments->captureOf($link)) !== null) {
            // Captured in the dashboard: kept, so the refund's events find the order too.
            $link->captureChargeId = $charge;
            $this->links->save($link);
        }
        if ($charge === null) {
            $this->orders->addNote($orderId, 'This credit slip was not refunded at Pay.com: the order has no captured payment. Release the authorization instead, or refund in the Pay.com dashboard.');

            return;
        }
        $left = $this->left($link, $charge, $order->currency);
        if ($left !== null && $left <= 0) {
            $this->orders->addNote($orderId, sprintf('Credit slip %d was not refunded at Pay.com: nothing is left to refund of payment %s in %s.', $slipId, $charge, strtoupper($order->currency)));

            return;
        }
        if ($left !== null && $left < $amount) {
            $this->orders->addNote($orderId, sprintf('Credit slip %d is for %s, but only %s is left to refund of the payment.', $slipId, RefundNotes::money($amount, $order->currency), RefundNotes::money($left, $order->currency)));
            $amount = $left;
        }
        $this->send($link, $orderId, $slipId, $charge, $amount, $order->currency);
    }

    /**
     * Asks Pay.com again about the refunds that aren't decided: the cron's, or those of the orders on
     * the page the merchant pressed "Check with Pay.com" on.
     *
     * @param int[]|null $orderIds
     *
     * @return int how many it asked about
     */
    public function followUp(?array $orderIds = null): int
    {
        $asked = 0;
        foreach ($this->refunds->open(self::PENDING_DAYS) as $refund) {
            $link = $this->links->findByPayment($refund['charge_id']) ?? $this->links->find($refund['order_id']);
            if ($link === null || ($orderIds !== null && !\in_array($refund['order_id'], $orderIds, true))) {
                continue;
            }
            ++$asked;
            try {
                $refund['status'] === Refunds::UNANSWERED ? $this->retry($link, $refund) : $this->check($link, $refund);
            } catch (ApiException|TransportException|NotConfigured $e) {
                // Asked again next time.
                $this->logger->info('Could not follow up a Pay.com refund', ['order_id' => $refund['order_id'], 'error' => \get_class($e)]);
            }
        }

        return $asked;
    }

    /**
     * What is left to refund of the charge; null when Pay.com doesn't say now (it refuses more than that
     * itself), 0 when it was paid in another currency than the slip's.
     */
    private function left(PaymentLink $link, string $chargeId, string $currency): ?int
    {
        try {
            $charge = $this->clients->forLink($link)->getCharge($chargeId);
        } catch (ApiException|TransportException|NotConfigured $e) {
            return null;
        }
        if (isset($charge['currency']) && strtolower((string) $charge['currency']) !== $currency) {
            return 0;
        }

        return isset($charge['amount']) ? (int) $charge['amount'] - (int) ($charge['amount_refunded'] ?? 0) : null;
    }

    private function send(PaymentLink $link, int $orderId, int $slipId, string $chargeId, int $amount, string $currency): void
    {
        $waiting = 'slip-' . $slipId;
        try {
            $refund = (new PaymentActions($this->clients->forLink($link)))->refund($chargeId, $amount, $link->reference . '-slip-' . $slipId, self::key($chargeId, $slipId), [
                'order_id' => (string) $link->orderId,
                'order_slip_id' => (string) $slipId,
            ]);
        } catch (ApiException|TransportException|NotConfigured $e) {
            $this->logger->warning('Pay.com refund failed', ['order_id' => $orderId, 'error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : \get_class($e)]);
            $first = $this->refunds->find($waiting) === null;
            if ($first) {
                $this->refunds->remember($waiting, $orderId, $slipId, $amount, $currency, $chargeId, Refunds::UNANSWERED);
            }
            if ($e instanceof UnknownOutcomeException) {
                $this->unknown($orderId, $slipId, $amount, $currency);
            } elseif ($e instanceof TransportException || ($e instanceof ApiException && $e->isSameKeyRetryable())) {
                if ($first) {
                    $this->orders->addNote($orderId, sprintf('Pay.com did not answer the refund of credit slip %d. It is asked again automatically, and never refunded twice.', $slipId));
                }
            } else {
                $this->refunds->setStatus($waiting, Refunds::FAILED);
                $this->orders->addNote($orderId, sprintf(
                    'The refund of credit slip %d at Pay.com failed: %s Refund it in the Pay.com dashboard.',
                    $slipId,
                    $e instanceof ApiException ? rtrim(Redact::text($e->getMessage()), '.') . '.' : 'This shop has no Pay.com key for the payment\'s environment.'
                ));
            }

            return;
        }
        $this->made($orderId, $slipId, $chargeId, $amount, $currency, $refund);
    }

    /**
     * @param Refund $refund
     */
    private function retry(PaymentLink $link, array $refund): void
    {
        if (strtotime($refund['date_add']) > time() - self::RETRY_SECONDS) {
            $this->send($link, $refund['order_id'], $refund['slip_id'], $refund['charge_id'], $refund['amount'], $refund['currency']);

            return;
        }
        $made = (new PaymentActions($this->clients->forLink($link)))->findRefund($refund['charge_id'], self::key($refund['charge_id'], $refund['slip_id']));
        if ($made !== null) {
            $this->made($refund['order_id'], $refund['slip_id'], $refund['charge_id'], $refund['amount'], $refund['currency'], $made);
        } else {
            $this->unknown($refund['order_id'], $refund['slip_id'], $refund['amount'], $refund['currency']);
        }
    }

    /**
     * @param Refund $refund
     */
    private function check(PaymentLink $link, array $refund): void
    {
        $now = $this->clients->forLink($link)->getRefund($refund['refund_id']);
        if (PaymentActions::isFailed($now)) {
            $this->notes->failed($refund['refund_id'], $refund['order_id'], $refund['slip_id'], $refund['amount'], $refund['currency'], $refund['charge_id']);
        } elseif (($now['status'] ?? null) === 'succeeded') {
            $this->notes->succeeded($refund);
        }
    }

    /**
     * @param array<string, mixed> $refund as Pay.com returned it
     */
    private function made(int $orderId, int $slipId, string $chargeId, int $amount, string $currency, array $refund): void
    {
        $this->refunds->forget('slip-' . $slipId);
        $refundId = isset($refund['id']) && (string) $refund['id'] !== '' ? (string) $refund['id'] : 'slip-' . $slipId;
        $pending = PaymentActions::isPending($refund);
        $this->refunds->remember($refundId, $orderId, $slipId, $amount, $currency, $chargeId, $pending ? Refunds::PENDING : Refunds::DONE);
        $this->orders->addNote($orderId, sprintf(
            $pending ? 'Refund of %s sent to Pay.com for credit slip %d (%s). Refund pending at the bank.' : 'Refunded %s at Pay.com for credit slip %d (%s).',
            RefundNotes::money($amount, $currency),
            $slipId,
            $refundId
        ));
    }

    /** Never sent again by itself: it could be refunded twice. */
    private function unknown(int $orderId, int $slipId, int $amount, string $currency): void
    {
        $this->refunds->setStatus('slip-' . $slipId, Refunds::UNKNOWN);
        $this->orders->addNote($orderId, sprintf(
            'Pay.com could not confirm the refund of %s for credit slip %d. Check the payment in the Pay.com dashboard, and refund it there if it isn\'t refunded.',
            RefundNotes::money($amount, $currency),
            $slipId
        ));
    }

    /** One per charge and slip: another shop's, or a reinstalled one's, slip 5 is another refund. */
    private static function key(string $chargeId, int $slipId): string
    {
        return 'refund-' . $chargeId . '-slip-' . $slipId;
    }
}
