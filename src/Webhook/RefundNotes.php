<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Webhook;

use PayCom\PrestaShop\Vendor\Commerce\Api\PaymentActions;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Vendor\Commerce\Webhook\Event;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\OrderBackend;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\Refunds;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What became of the refunds of an order's payment, noted on the order once each:
 *
 * - one made in Pay.com's dashboard, to record with a credit slip in PrestaShop (Order\SlipRefunds then
 *   links the two and refunds nothing). Never booked as a credit slip by itself. Refunds the module made
 *   (credit slips, late or duplicate payments given back, denied reviews) aren't noted here;
 * - one that failed after Pay.com took it, the module's own too: the customer didn't get the money. The
 *   order page's Pay.com block shows it until it is refunded again.
 *
 * @phpstan-import-type Refund from Refunds
 */
class RefundNotes
{
    /** @var LinkRepository */
    private $links;

    /** @var OrderBackend */
    private $orders;

    /** @var Refunds */
    private $refunds;

    /** @var Logger */
    private $logger;

    public function __construct(LinkRepository $links, OrderBackend $orders, Refunds $refunds, Logger $logger)
    {
        $this->links = $links;
        $this->orders = $orders;
        $this->refunds = $refunds;
        $this->logger = $logger;
    }

    /** The order the refund belongs to (to finalize again), or null. */
    public function record(Event $event): ?int
    {
        $chargeId = (string) $event->chargeId();
        $refundId = (string) $event->refundId();
        $amount = isset($event->data['amount']) ? (int) $event->data['amount'] : 0;
        $currency = strtolower((string) ($event->data['currency'] ?? ''));
        $failed = $this->refunds->failedOf($chargeId, $amount, $currency);
        $link = $this->links->findByPayment($chargeId) ?? $this->givenBack($event, $chargeId, $failed);
        $order = $link !== null ? $this->orders->load($link->orderId) : null;
        if ($link === null || $order === null) {
            return null;
        }
        if (strpos($refundId, 'rfnd_') !== 0) {
            // charge.refunded comes with each refund.succeeded; one note is enough.
            return $link->orderId;
        }
        $currency = $currency !== '' ? $currency : $order->currency;
        $slipId = (int) self::metadata($event, 'order_slip_id');
        $waiting = $slipId > 0 ? $this->refunds->find('slip-' . $slipId) : null;
        if ($event->isRefundFailure()) {
            if ($waiting !== null) {
                // Its answer never came: this is it, and it isn't sent again.
                $this->refunds->forget($waiting['refund_id']);
            }
            $this->failed($refundId, $waiting['order_id'] ?? $link->orderId, $slipId, $amount, $currency, $chargeId);

            return $link->orderId;
        }
        if ($event->type !== 'refund.succeeded') {
            return $link->orderId;
        }
        $known = $this->refunds->find($refundId);
        if ($known !== null) {
            $this->succeeded($known);
        } elseif (self::metadata($event, PaymentActions::REFUND_KEY) !== '') {
            // Made by this module: whoever made it notes it, unless Pay.com's answer never came.
            if ($waiting !== null) {
                $this->refunds->forget($waiting['refund_id']);
                $this->refunds->remember($refundId, $waiting['order_id'], $slipId, $amount, $currency, $chargeId, Refunds::PENDING);
                $this->succeeded(['refund_id' => $refundId, 'status' => Refunds::PENDING, 'amount' => $amount, 'currency' => $currency] + $waiting);
            }
        } elseif ($failed !== null) {
            $this->refunds->setStatus($failed['refund_id'], Refunds::REPLACED);
            $this->refunds->remember($refundId, $failed['order_id'], $failed['slip_id'], $amount, $currency, $chargeId);
            $this->orders->addNote($failed['order_id'], sprintf(
                'The refund of %s that was missing was made in Pay.com (%s).',
                self::money($amount, $currency),
                $refundId
            ));
        } elseif (!\in_array($chargeId, $link->voidedPaymentIds, true)) {
            $this->orders->addNote($link->orderId, sprintf(
                'A refund of %s was made in Pay.com (%s). To record it here, create a credit slip of the same amount: it is linked to this refund, and nothing is refunded again.',
                self::money($amount, $currency),
                $refundId
            ));
            $this->refunds->remember($refundId, $link->orderId, 0, $amount, $currency, $chargeId);
            $this->logger->info('Noted a Pay.com dashboard refund', ['order_id' => $link->orderId, 'refund_id' => $refundId]);
        }

        return $link->orderId;
    }

    /**
     * A refund that was pending at the bank went through.
     *
     * @param Refund $refund
     */
    public function succeeded(array $refund): void
    {
        if ($refund['status'] !== Refunds::PENDING) {
            return;
        }
        $this->refunds->setStatus($refund['refund_id'], Refunds::DONE);
        $this->orders->addNote($refund['order_id'], sprintf('The refund of %s went through (%s).', self::money($refund['amount'], $refund['currency']), $refund['refund_id']));
    }

    /** A refund Pay.com took and that then failed: noted once, whoever says it first (its event, the cron). */
    public function failed(string $refundId, int $orderId, int $slipId, int $amount, string $currency, string $chargeId): void
    {
        $known = $this->refunds->find($refundId);
        if ($known !== null && \in_array($known['status'], [Refunds::FAILED, Refunds::REPLACED], true)) {
            return;
        }
        if ($known === null) {
            $this->refunds->remember($refundId, $orderId, $slipId, $amount, $currency, $chargeId, Refunds::FAILED);
        } else {
            $this->refunds->setStatus($refundId, Refunds::FAILED);
        }
        $this->orders->addNote($known['order_id'] ?? $orderId, sprintf(
            'The refund of %s failed (%s): the customer did not get the money. Refund it again in the Pay.com dashboard.',
            self::money($amount, $currency),
            $refundId
        ));
        $this->logger->warning('A Pay.com refund failed', ['order_id' => $orderId, 'refund_id' => $refundId]);
    }

    public static function money(int $amount, string $currency): string
    {
        return Money::fromMinorUnits($amount, $currency) . ' ' . strtoupper($currency);
    }

    /**
     * The order of a payment that was given back: a late or duplicate one isn't the order's payment, but
     * its refund names the order; one made again in the dashboard is known by the one that failed.
     *
     * @param Refund|null $failed
     */
    private function givenBack(Event $event, string $chargeId, ?array $failed): ?PaymentLink
    {
        $orderId = (string) (self::metadata($event, 'order_id') ?: ($failed['order_id'] ?? ''));
        $link = ctype_digit($orderId) ? $this->links->find((int) $orderId) : null;

        return $link !== null && ($failed !== null || \in_array($chargeId, $link->voidedPaymentIds, true)) ? $link : null;
    }

    /** A value of the refund's metadata, which an event may carry as {"fields": {"key": {"stringValue": …}}}. */
    private static function metadata(Event $event, string $key): string
    {
        $metadata = isset($event->data['metadata']) && \is_array($event->data['metadata']) ? $event->data['metadata'] : [];
        $value = $metadata[$key] ?? $metadata['fields'][$key]['stringValue'] ?? $metadata['fields'][$key]['string_value'] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }
}
