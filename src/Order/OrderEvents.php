<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What the merchant's own order changes mean for the payment (the module's own changes are
 * ignored, PsOrderBackend::$changing):
 *
 * - shipped (a state with "shipped"), with Capture when the order ships on: an authorized order's
 *   hold is captured first; if Pay.com refuses, the state change is stopped with the reason, so an
 *   order is never marked shipped and paid without its money. PrestaShop then records the payment
 *   its shipped state makes, which gets the capture's charge as its transaction id.
 * - cancelled: an unpaid order's session is blocked (a payment that goes through anyway is refunded
 *   by the Finalizer); an authorized order's hold is released; a payment in review is given back, as
 *   Deny does. A paid order the merchant cancels is left as they decided: refunds are credit slips.
 * - a credit slip refunds its amount at Pay.com (SlipRefunds), unless the customer got a voucher for it.
 */
class OrderEvents
{
    /** @var array<int, string> orders captured in this request: their shipped state's payment gets the charge */
    private static $captured = [];

    /** @var array<int, array{message: string, last_payment: int}> orders whose capture failed in this request */
    private static $failed = [];

    /** @var array<int, true> orders to hold for review once PrestaShop saved their shipped state */
    private static $toReview = [];

    /** @var Settings */
    private $settings;

    /** @var LinkRepository */
    private $links;

    /** @var OrderActions */
    private $actions;

    /** @var SlipRefunds */
    private $slips;

    /** @var SessionBlocker */
    private $blocker;

    /** @var Settlement */
    private $settlement;

    /** @var OrderBackend */
    private $orders;

    /** @var OrderStates */
    private $states;

    /** @var Logger */
    private $logger;

    public function __construct(
        Settings $settings,
        LinkRepository $links,
        OrderActions $actions,
        SlipRefunds $slips,
        SessionBlocker $blocker,
        Settlement $settlement,
        OrderBackend $orders,
        OrderStates $states,
        Logger $logger,
    ) {
        $this->settings = $settings;
        $this->links = $links;
        $this->actions = $actions;
        $this->slips = $slips;
        $this->blocker = $blocker;
        $this->settlement = $settlement;
        $this->orders = $orders;
        $this->states = $states;
        $this->logger = $logger;
    }

    /**
     * actionOrderStatusUpdate, before PrestaShop changes the state.
     *
     * @throws CaptureFailed to stop shipping an order whose capture failed
     */
    public function beforeStateChange(int $orderId, int $newStateId): void
    {
        if (PsOrderBackend::$changing) {
            return;
        }
        $order = $this->orders->load($orderId);
        if ($order === null || $order->module !== Settings::MODULE_NAME) {
            return;
        }
        $primary = $this->actions->primaryOf($orderId);
        $link = $this->links->find($primary);
        if ($link === null) {
            return;
        }
        if ($newStateId === $this->states->cancelled()) {
            $this->cancelled($link);

            return;
        }
        if ($this->orders->stateIs($newStateId, 'shipped')
            && $link->paymentState === PaymentLink::STATE_AUTHORIZED
            && $this->settings->captureOnShipping(Scope::shop($order->shopId, $order->shopGroupId))
        ) {
            try {
                $this->settlement->locked($primary, function () use ($link, $orderId): void {
                    $charge = $this->actions->captureHold($link);
                    $link->paymentState = PaymentLink::STATE_PAID;
                    $this->links->save($link);
                    self::$captured[$orderId] = $charge;
                });
            } catch (CaptureFailed $e) {
                // PrestaShop 9 stops the state change and shows the message. PrestaShop 8 carries on
                // (its hooks swallow exceptions): afterStateChange() undoes the payment it records.
                self::$failed[$orderId] = [
                    'message' => $e->getMessage(),
                    'last_payment' => $this->orders->lastPayment(),
                ];
                throw $e;
            }
        }
    }

    /** actionOrderStatusPostUpdate: the payment PrestaShop recorded for the shipped state gets the charge. */
    public function afterStateChange(int $orderId): void
    {
        if (isset(self::$failed[$orderId])) {
            $this->shippedWithoutCapture($orderId, self::$failed[$orderId]);
            unset(self::$failed[$orderId]);

            return;
        }
        if (!isset(self::$captured[$orderId])) {
            return;
        }
        $charge = self::$captured[$orderId];
        unset(self::$captured[$orderId]);
        $order = $this->orders->load($orderId);
        if ($order === null) {
            return;
        }
        if (!$this->orders->hasPayment($orderId, $charge)) {
            $updated = \Db::getInstance()->update(
                'order_payment',
                ['transaction_id' => pSQL($charge)],
                'order_reference = \'' . pSQL($order->reference) . '\' AND (transaction_id IS NULL OR transaction_id = \'\')',
                1
            );
            if (!$updated || \Db::getInstance()->Affected_Rows() < 1) {
                // The shipped state isn't a paid one: record the payment.
                $total = Money::fromMinorUnits(PsOrderGateway::amount($this->orders->group($order)), $order->currency);
                $this->orders->addPayment($orderId, $total, $charge, []);
            }
        }
        $this->orders->addNote($orderId, sprintf('Captured when the order shipped (%s).', $charge));
    }

    /**
     * actionOrderSlipAdd: the newest credit slip of the order, refunded at Pay.com.
     *
     * @param bool $voucher the merchant ticked "Generate a voucher": the customer gets that instead of the money
     */
    public function slipAdded(int $orderId, bool $voucher = false): void
    {
        $order = $this->orders->load($orderId);
        if ($order === null || $order->module !== Settings::MODULE_NAME) {
            return;
        }
        $slip = \Db::getInstance()->getRow(
            'SELECT os.id_order_slip, os.total_products_tax_excl, os.total_products_tax_incl, os.total_shipping_tax_incl, o.total_discounts,'
            . ' (SELECT SUM(osd.total_price_tax_excl) FROM `' . _DB_PREFIX_ . 'order_slip_detail` osd WHERE osd.id_order_slip = os.id_order_slip) AS lines_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'order_slip` os INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.id_order = os.id_order'
            . ' WHERE os.id_order = ' . (int) $orderId . ' ORDER BY os.id_order_slip DESC',
            false
        );
        if (!\is_array($slip) || $slip === []) {
            return;
        }
        if ($voucher) {
            $this->orders->addNote($orderId, sprintf('Credit slip %d was not refunded at Pay.com: the customer got a voucher for it instead.', (int) $slip['id_order_slip']));

            return;
        }
        $total = (float) $slip['total_products_tax_incl'] + (float) $slip['total_shipping_tax_incl'] - self::voucherShare($slip);
        $this->slips->refund($orderId, $this->actions->primaryOf($orderId), (int) $slip['id_order_slip'], Money::roundToMinorUnits(sprintf('%.6F', $total), $order->currency));
    }

    /**
     * What the customer had paid with a voucher, when the slip leaves it out ("Product(s) price,
     * excluding amount of initial voucher"). PrestaShop then takes the order's vouchers off the
     * slip's products without tax only, not off those with tax: the two no longer match its lines.
     *
     * @param array<string, mixed> $slip
     */
    private static function voucherShare(array $slip): float
    {
        $vouchers = (float) $slip['total_discounts'];
        // The lines and the total also differ by some cents of rounding.
        $leftOut = $slip['lines_tax_excl'] !== null
            && $vouchers > 0
            && (float) $slip['lines_tax_excl'] - (float) $slip['total_products_tax_excl'] > $vouchers / 2;

        return $leftOut ? $vouchers : 0.0;
    }

    /**
     * PrestaShop 8 shipped an order whose capture failed, and recorded a payment for it (its shipped
     * state is a paid one): that payment never happened, so it goes, and the order is held for review
     * with the reason; it stays shipped in its history.
     *
     * @param array{message: string, last_payment: int} $failure
     */
    private function shippedWithoutCapture(int $orderId, array $failure): void
    {
        $order = $this->orders->load($orderId);
        if ($order === null) {
            return;
        }
        $this->orders->dropPaymentsAfter($orderId, $failure['last_payment']);
        $link = $this->links->forOrder($this->actions->primaryOf($orderId));
        $link->paymentState = PaymentLink::STATE_REVIEW;
        $this->links->save($link);
        $this->orders->addNote($orderId, $failure['message'] . ' The order was marked shipped anyway. Press Accept payment: while the payment is still authorized it can then be captured. Otherwise, ask the customer to pay again.');
        // The shipped state is saved on the order after this hook (OrderHistory::add): the review
        // state follows once it is.
        self::$toReview[$orderId] = true;
    }

    /** actionObjectOrderUpdateAfter: an order shipped without its capture goes to review now. */
    public function orderSaved(int $orderId): void
    {
        if (!isset(self::$toReview[$orderId])) {
            return;
        }
        unset(self::$toReview[$orderId]);
        $this->orders->changeState($orderId, $this->states->review());
    }

    private function cancelled(PaymentLink $link): void
    {
        switch ($link->paymentState) {
            case PaymentLink::STATE_PENDING:
                $blocked = $this->blocker->block($link);
                $link->paymentState = PaymentLink::STATE_CANCELLED;
                if ($blocked === SessionBlocker::IN_FLIGHT) {
                    $link->inProgressSince = $link->inProgressSince ?? date('Y-m-d H:i:s');
                    $this->orders->addNote($link->orderId, 'A payment for this cancelled order is still being processed. If it goes through, it is refunded automatically.');
                }
                $this->links->save($link);
                if ($blocked === SessionBlocker::IN_FLIGHT || $blocked === SessionBlocker::PROCESSED) {
                    // Paid or paying meanwhile: the Finalizer refunds it now the order is cancelled.
                    $this->logger->info('Cancelled a Pay.com order whose payment was in flight', ['order_id' => $link->orderId]);
                }
                break;
            case PaymentLink::STATE_PROCESSING:
                $this->orders->addNote($link->orderId, sprintf('The order was cancelled while payment %s was still clearing at the bank. If it clears, refund it in the Pay.com dashboard.', $link->paymentId));
                break;
            case PaymentLink::STATE_AUTHORIZED:
                $released = $this->blocker->cancelHold($link);
                if ($released) {
                    $link->voidedPaymentIds[] = (string) $link->paymentId;
                }
                $link->paymentState = PaymentLink::STATE_CANCELLED;
                $this->links->save($link);
                $this->orders->addNote($link->orderId, $released
                    ? sprintf('Authorization %s released: the order was cancelled.', $link->paymentId)
                    : sprintf('The order was cancelled, but Pay.com could not release authorization %s: release it in the Pay.com dashboard.', $link->paymentId));
                break;
            case PaymentLink::STATE_REVIEW:
                $denied = $this->actions->run(OrderActions::DENY_CANCELLED, $link->orderId);
                if ($denied['type'] !== 'success') {
                    $this->orders->addNote($link->orderId, sprintf(
                        'The order was cancelled while its payment was in review. %s Press Deny payment in the Pay.com block of this page to give it back.',
                        $denied['message']
                    ));
                }
                break;
        }
    }
}
