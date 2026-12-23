<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Finalizer\Outcome;
use PayCom\PrestaShop\Order\CartRestores;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\OrderStates;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\Settlement;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Keeps the shopper's cart until the order holds a payment. PrestaShop never orders a cart twice
 * and drops an ordered cart from the visitor's cookie, so a shopper whose Pay.com order is still
 * unpaid (declined, abandoned at the provider, payment error) gets a copy of its cart: products,
 * customizations and vouchers, as PrestaShop's own reorder copies them. The unpaid order stays
 * as it is; placing an order from the copy settles it first (Attacher). While its payment waits for
 * its funds there is no copy: they would pay twice.
 */
class CartRestorer
{
    /** @var LinkRepository */
    private $links;

    /** @var CartRestores */
    private $restores;

    /** @var OrderStates */
    private $states;

    /** @var Settlement */
    private $settlement;

    public function __construct(LinkRepository $links, CartRestores $restores, OrderStates $states, Settlement $settlement)
    {
        $this->settlement = $settlement;
        $this->links = $links;
        $this->restores = $restores;
        $this->states = $states;
    }

    /**
     * actionFrontControllerInitBefore: the visitor's cart was ordered by their own unpaid Pay.com order.
     */
    public function restoreIfUnpaid(\Context $context): void
    {
        $cartId = (int) \PayCom\PrestaShop\Support\CookieValue::get($context->cookie, 'id_cart');
        if ($cartId <= 0) {
            return;
        }
        $orderId = self::firstOrderOf($cartId);
        if ($orderId <= 0) {
            return;
        }
        $link = $this->links->find($orderId);
        if ($link === null || !\in_array($link->paymentState, [PaymentLink::STATE_PENDING, PaymentLink::STATE_FAILED], true)) {
            return;
        }
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order) || $order->module !== 'pay_com_payments' || !self::visitorsOrder($order, $context)
            || !($this->states->isAwaiting((int) $order->current_state) || (int) $order->current_state === $this->states->error())
        ) {
            return;
        }
        if ($link->inProgressSince !== null && !$this->unpaidAfterAll($link)) {
            return;
        }
        $this->restore($orderId, $context);
    }

    /** Whether a payment that was waiting for its funds came to nothing; false when Pay.com doesn't say. */
    private function unpaidAfterAll(PaymentLink $link): bool
    {
        try {
            $outcome = $this->settlement->settle($link->orderId, 'cart')->outcome;

            return $outcome === Outcome::FAILED || $outcome === Outcome::NO_SESSION
                || ($outcome === Outcome::PENDING && !$this->settlement->inProgress($link));
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * The order is the visitor's: their customer's, or a guest's that the express buttons made for
     * a visitor who isn't signed in (their cookie named its cart).
     */
    public static function visitorsOrder(\Order $order, \Context $context): bool
    {
        $visitor = (int) \PayCom\PrestaShop\Support\CookieValue::get($context->cookie, 'id_customer');
        if ($visitor > 0) {
            return (int) $order->id_customer === $visitor;
        }

        return (bool) (new \Customer((int) $order->id_customer))->is_guest;
    }

    /** A copy of the order's cart in the visitor's cookie; its id, or 0. */
    public function restore(int $orderId, \Context $context): int
    {
        $order = new \Order($orderId);
        $cart = new \Cart((int) $order->id_cart);
        if (!\Validate::isLoadedObject($cart)) {
            return 0;
        }
        // PrestaShop prices the copy's products against the context's cart (its reorder runs once the
        // storefront has one); before the storefront's set-up there is none yet.
        $previous = [$context->cart, $context->currency];
        $context->cart = $cart;
        if (!$context->currency instanceof \Currency || !$context->currency->id) {
            $context->currency = new \Currency((int) $cart->id_currency);
        }
        try {
            $copy = $cart->duplicate();
        } finally {
            [$context->cart, $context->currency] = $previous;
        }
        if (!\is_array($copy) || empty($copy['success']) || !$copy['cart'] instanceof \Cart) {
            if (\is_array($copy) && $copy['cart'] instanceof \Cart && $copy['cart']->id) {
                $copy['cart']->delete();
            }

            return 0;
        }
        $new = $copy['cart'];
        if (\CartRule::isFeatureActive()) {
            foreach ($cart->getCartRules() as $rule) {
                $new->addCartRule((int) $rule['id_cart_rule']);
            }
        }
        $this->restores->record((int) $new->id, $orderId);
        \PayCom\PrestaShop\Support\CookieValue::set($context->cookie, 'id_cart', (string) (int) $new->id);
        $context->cart = $new;
        $context->cookie->write();

        return (int) $new->id;
    }

    /**
     * The order was paid: a copy of its cart the visitor was given meanwhile (another tab) is
     * emptied, so the paid goods don't stay in the cart.
     */
    public function releaseCopies(int $paidOrderId, \Context $context): void
    {
        $cartId = (int) \PayCom\PrestaShop\Support\CookieValue::get($context->cookie, 'id_cart');
        if ($cartId <= 0 || !\in_array($paidOrderId, $this->restores->origins($cartId), true) || \Order::getIdByCartId($cartId)) {
            return;
        }
        $cart = new \Cart($cartId);
        if (\Validate::isLoadedObject($cart)) {
            $cart->delete();
        }
        \PayCom\PrestaShop\Support\CookieValue::forget($context->cookie, 'id_cart');
        $context->cookie->write();
    }

    public static function firstOrderOf(int $cartId): int
    {
        return (int) \Db::getInstance()->getValue('SELECT MIN(id_order) FROM `' . _DB_PREFIX_ . 'orders` WHERE id_cart = ' . (int) $cartId);
    }
}
