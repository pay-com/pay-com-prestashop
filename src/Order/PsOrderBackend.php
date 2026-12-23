<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * OrderBackend on PrestaShop's Order, OrderHistory, OrderPayment and customer threads.
 */
final class PsOrderBackend implements OrderBackend
{
    /**
     * Set while the module itself changes an order's state, so its actionOrderStatusUpdate hook tells
     * the module's changes from the merchant's.
     *
     * @var bool
     */
    public static $changing = false;

    public function load(int $orderId): ?OrderView
    {
        if ($orderId <= 0) {
            return null;
        }
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order)) {
            return null;
        }

        return self::view($order);
    }

    public function group(OrderView $order): array
    {
        if ($order->reference === '') {
            return [$order];
        }
        $views = [];
        foreach (\Order::getByReference($order->reference) as $sibling) {
            if ($sibling instanceof \Order && (int) $sibling->id_shop === $order->shopId) {
                $views[(int) $sibling->id] = self::view($sibling);
            }
        }
        if (!isset($views[$order->id])) {
            $views[$order->id] = $order;
        }
        ksort($views);

        return array_values($views);
    }

    public function stateIs(int $stateId, string $flag): bool
    {
        if ($stateId <= 0) {
            return false;
        }
        $state = new \OrderState($stateId);

        return \Validate::isLoadedObject($state) && isset($state->{$flag}) && (bool) $state->{$flag};
    }

    public function changeState(int $orderId, int $stateId, bool $email = true): void
    {
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order) || $stateId <= 0 || (int) $order->current_state === $stateId) {
            return;
        }
        $previous = self::$changing;
        self::$changing = true;
        // Invoices and emails are computed in the order's currency, whoever changes its state.
        $context = \Context::getContext();
        $currency = $context->currency;
        $context->currency = new \Currency((int) $order->id_currency);
        try {
            $this->takeStockAgain($order, $stateId);
            $history = new \OrderHistory();
            $history->id_order = (int) $order->id;
            $history->id_employee = 0;
            // Existing payments (the one addPayment() recorded) go on the invoice: never a second one.
            $history->changeIdOrderState($stateId, $order, true);
            if ($email) {
                $history->addWithemail(true);
            } else {
                $history->add(true);
            }
        } finally {
            self::$changing = $previous;
            $context->currency = $currency;
        }
    }

    public function addPayment(int $orderId, string $amount, string $transactionId, array $card): void
    {
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order) || $this->hasPayment($orderId, $transactionId)) {
            return;
        }
        // The order's payment name: the method the shopper picked ("Pay.com (PayPal)"), or the module's.
        $method = (string) $order->payment;
        if ($method === '') {
            $module = \Module::getInstanceByName('pay_com_payments');
            $method = $module instanceof \Module ? (string) $module->displayName : 'Pay.com';
        }
        if (!$this->claimPayment($order, $amount, $transactionId)) {
            $order->addOrderPayment($amount, $method, $transactionId);
        }
        if (($card['last4'] ?? '') === '' && ($card['brand'] ?? '') === '') {
            return;
        }
        foreach (\OrderPayment::getByOrderReference($order->reference) as $payment) {
            if ($payment instanceof \OrderPayment && (string) $payment->transaction_id === $transactionId) {
                $payment->card_number = ($card['last4'] ?? '') !== '' ? '**** ' . $card['last4'] : '';
                $payment->card_brand = (string) ($card['brand'] ?? '');
                $payment->card_expiration = (string) ($card['exp'] ?? '');
                $payment->card_holder = (string) ($card['holder'] ?? '');
                $payment->update();
            }
        }
    }

    public function hasPayment(int $orderId, string $transactionId): bool
    {
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order) || $transactionId === '') {
            return false;
        }
        foreach (\OrderPayment::getByOrderReference($order->reference) as $payment) {
            if ($payment instanceof \OrderPayment && (string) $payment->transaction_id === $transactionId) {
                return true;
            }
        }

        return false;
    }

    public function lastPayment(): int
    {
        return (int) \Db::getInstance()->getValue('SELECT MAX(id_order_payment) FROM `' . _DB_PREFIX_ . 'order_payment`', false);
    }

    public function dropPaymentsAfter(int $orderId, int $lastPayment): void
    {
        $db = \Db::getInstance();
        $rows = $db->executeS(
            'SELECT op.id_order_payment, op.amount FROM `' . _DB_PREFIX_ . 'order_payment` op'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'order_invoice_payment` oip ON oip.id_order_payment = op.id_order_payment'
            . ' WHERE oip.id_order = ' . (int) $orderId . ' AND op.id_order_payment > ' . (int) $lastPayment
            . ' AND (op.transaction_id IS NULL OR op.transaction_id = \'\')',
            true,
            false
        );
        $dropped = 0.0;
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $db->delete('order_payment', 'id_order_payment = ' . (int) $row['id_order_payment']);
            $db->delete('order_invoice_payment', 'id_order_payment = ' . (int) $row['id_order_payment']);
            $dropped += (float) $row['amount'];
        }
        if ($dropped > 0) {
            // Through the model, which PrestaShop keeps in memory and saves again after a state change.
            $order = new \Order($orderId);
            $order->total_paid_real = max(0, round((float) $order->total_paid_real - $dropped, 6));
            $order->update();
        }
    }

    public function addNote(int $orderId, string $note): void
    {
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order)) {
            return;
        }
        $customer = new \Customer((int) $order->id_customer);
        $threadId = (int) \CustomerThread::getIdCustomerThreadByEmailAndIdOrder((string) $customer->email, (int) $order->id);
        if ($threadId <= 0) {
            $thread = new \CustomerThread();
            $thread->id_contact = 0;
            $thread->id_customer = (int) $order->id_customer;
            $thread->id_shop = (int) $order->id_shop;
            $thread->id_order = (int) $order->id;
            $thread->id_lang = (int) $order->id_lang;
            $thread->email = (string) $customer->email;
            $thread->status = 'open';
            $thread->token = \Tools::passwdGen(12);
            $thread->add();
            $threadId = (int) $thread->id;
        }
        $message = new \CustomerMessage();
        $message->id_customer_thread = $threadId;
        $message->id_employee = 0;
        $message->message = 'Pay.com: ' . \Tools::substr(strip_tags($note), 0, 1500);
        $message->private = true;
        $message->add();
    }

    /**
     * A payment PrestaShop recorded itself, for this amount and without a transaction id, when the
     * merchant moved the order to a paid state before the money arrived: this is that payment.
     */
    private function claimPayment(\Order $order, string $amount, string $transactionId): bool
    {
        foreach (\OrderPayment::getByOrderReference($order->reference) as $payment) {
            if ($payment instanceof \OrderPayment && (string) $payment->transaction_id === '' && abs((float) $payment->amount - (float) $amount) < 0.005) {
                $payment->transaction_id = $transactionId;

                return $payment->update();
            }
        }

        return false;
    }

    /**
     * A failed or cancelled order gave its stock back. PrestaShop 8 takes it again only on the way to a
     * state that counts as a sale; on the way to the module's review, funds or awaiting states the
     * products would stay for sale. PrestaShop 9 takes it itself.
     */
    private function takeStockAgain(\Order $order, int $stateId): void
    {
        $closed = [(int) \Configuration::get('PS_OS_ERROR'), (int) \Configuration::get('PS_OS_CANCELED')];
        if (version_compare(_PS_VERSION_, '9.0.0', '>=') || !\in_array((int) $order->current_state, $closed, true)
            || \in_array($stateId, $closed, true) || $this->stateIs($stateId, 'logable')
        ) {
            return;
        }
        foreach ($order->getProductsDetail() as $product) {
            \StockAvailable::updateQuantity(
                (int) $product['product_id'],
                (int) $product['product_attribute_id'],
                -(int) $product['product_quantity'],
                (int) $order->id_shop
            );
        }
    }

    private static function view(\Order $order): OrderView
    {
        $currency = new \Currency((int) $order->id_currency);
        $customer = new \Customer((int) $order->id_customer);

        return new OrderView(
            (int) $order->id,
            (string) $order->reference,
            (int) $order->id_shop,
            (int) $order->id_shop_group,
            (int) $order->id_cart,
            (int) $order->id_customer,
            (bool) $customer->is_guest,
            (string) $currency->iso_code,
            sprintf('%.6F', (float) $order->total_paid_tax_incl),
            (int) $order->current_state,
            (string) $order->module,
            (string) $order->secure_key
        );
    }
}
