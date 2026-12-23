<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Order\HeldMail;
use PayCom\PrestaShop\Order\OrderBackend;
use PayCom\PrestaShop\Order\OrderStates;
use PayCom\PrestaShop\Order\OrderView;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Place order, the PrestaShop side (README, "Flow", step 2): PrestaShop's own placement
 * (validateOrder(): stock, vouchers, carriers, other modules' hooks) creates the order in "Awaiting
 * Pay.com payment" with its confirmation email held back, then the Attacher ties the shown session
 * to it. Nothing is charged here.
 *
 * Pressing Place order again on the same page (after a declined card) pays the same order: the
 * cart it ordered is still the one the page was opened with.
 *
 * The order's payment names the method the shopper picked ("Pay.com (PayPal)"), and follows a
 * new pick when the same order is paid again with another method.
 */
class Placement
{
    /** @var \Pay_com_payments */
    private $module;

    /** @var Attacher */
    private $attacher;

    /** @var OrderBackend */
    private $orders;

    /** @var OrderStates */
    private $states;

    /** @var CustomerReference */
    private $references;

    /** @var Logger */
    private $logger;

    public function __construct(\Pay_com_payments $module, Attacher $attacher, OrderBackend $orders, OrderStates $states, CustomerReference $references, Logger $logger)
    {
        $this->module = $module;
        $this->attacher = $attacher;
        $this->orders = $orders;
        $this->states = $states;
        $this->references = $references;
        $this->logger = $logger;
    }

    /**
     * @param int $cartId the visitor's cart as their cookie named it before PrestaShop let go of an ordered one
     * @param string $paymentName what the order's payment says (PaymentOptions::paymentName()); the module's name when ''
     *
     * @return array<string, mixed>
     *
     * @throws OrderCannotBePaid
     */
    public function place(\Context $context, int $cartId, string $shownSessionId, string $savedCard = '', string $slot = SessionStore::SLOT_CART, string $paymentName = ''): array
    {
        $customer = $context->customer;
        if (!$customer instanceof \Customer || !\Validate::isLoadedObject($customer)) {
            throw new OrderCannotBePaid('Please fill in your details before paying.');
        }
        $named = $paymentName !== '' && \Validate::isGenericName($paymentName);
        $order = $this->existingOrder($cartId, (int) $customer->id);
        if ($order === null) {
            $order = $this->newOrder($context, $cartId, $customer, $named ? $paymentName : (string) $this->module->displayName);
        } elseif ($named) {
            $this->renamePayment((int) $order->cartId, $paymentName);
        }
        $registered = !(bool) $customer->is_guest;

        return $this->attacher->attach(
            $order,
            $shownSessionId,
            $slot,
            (string) $order->cartId,
            $this->references->current((int) $customer->id, $registered, $context->cookie),
            $registered,
            $savedCard
        );
    }

    /** The visitor's own Pay.com order of this cart, placed on this page a moment ago. */
    private function existingOrder(int $cartId, int $customerId): ?OrderView
    {
        $orderId = CartRestorer::firstOrderOf($cartId);
        if ($orderId <= 0) {
            return null;
        }
        $order = $this->orders->load($orderId);
        if ($order === null || $order->module !== 'pay_com_payments' || $order->customerId !== $customerId) {
            throw new OrderCannotBePaid('This cart was already ordered. Please check your order history.');
        }

        return $order;
    }

    private function newOrder(\Context $context, int $cartId, \Customer $customer, string $paymentName): OrderView
    {
        $cart = new \Cart($cartId);
        if (!\Validate::isLoadedObject($cart) || (int) $cart->id_customer !== (int) $customer->id
            || (int) $cart->id_address_delivery === 0 || (int) $cart->id_address_invoice === 0
            || !$this->module->active
        ) {
            throw new OrderCannotBePaid('Please complete the checkout steps before paying.');
        }
        if (!$this->offered($cart)) {
            throw new OrderCannotBePaid('This payment method is not available for this order.');
        }
        if ($cart->nbProducts() < 1 || $cart->checkQuantities() !== true) {
            throw new OrderCannotBePaid('Some products in your cart are no longer available in the quantity you chose.');
        }
        $currency = new \Currency((int) $cart->id_currency);
        $total = (float) $cart->getOrderTotal(true, \Cart::BOTH);
        if (Money::roundToMinorUnits(sprintf('%.6F', $total), (string) $currency->iso_code) <= 0) {
            throw new OrderCannotBePaid('There is nothing to pay for this order.');
        }
        $previousCart = $context->cart;
        try {
            HeldMail::hold(function () use ($cart, $total, $currency, $customer, $paymentName): void {
                $this->module->validateOrder(
                    (int) $cart->id,
                    $this->states->awaiting(),
                    $total,
                    $paymentName,
                    null,
                    [],
                    (int) $currency->id,
                    false,
                    (string) $customer->secure_key
                );
            });
        } catch (\PrestaShopException $e) {
            $this->logger->warning('PrestaShop refused the order', ['cart_id' => (int) $cart->id, 'error' => \get_class($e)]);
            throw new OrderCannotBePaid('Your order could not be placed. Please check your cart and try again.');
        } finally {
            // validateOrder() replaces the context's cart with the ordered one.
            $context->cart = $previousCart;
        }
        $order = $this->orders->load(CartRestorer::firstOrderOf((int) $cart->id));
        if ($order === null) {
            throw new OrderCannotBePaid('Your order could not be placed. Please check your cart and try again.');
        }
        $this->logger->info('Pay.com order placed', ['order_id' => $order->id, 'cart_id' => (int) $cart->id]);

        return $order;
    }

    /** Paid again with another method: the cart's orders (all of a split) say the new one. */
    private function renamePayment(int $cartId, string $paymentName): void
    {
        \Db::getInstance()->update(
            'orders',
            ['payment' => pSQL($paymentName)],
            'id_cart = ' . $cartId . ' AND module = \'pay_com_payments\' AND payment <> \'' . pSQL($paymentName) . '\''
        );
    }

    /** Pay.com is one of the payment options PrestaShop offers this cart (currency, country, carrier). */
    private function offered(\Cart $cart): bool
    {
        foreach (\Module::getPaymentModules() as $module) {
            if (($module['name'] ?? '') === 'pay_com_payments') {
                return $this->module->isUsableForCart($cart);
            }
        }

        return false;
    }

    /** What a shop scope is for a cart. */
    public static function scopeOf(\Cart $cart): Scope
    {
        return Scope::shop((int) $cart->id_shop, (int) $cart->id_shop_group);
    }
}
