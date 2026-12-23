<?php

/**
 * GET module/pay_com_payments/return?t=<token>: where the shopper lands after paying (and providers send
 * them back). The token alone finds the order; the Finalizer decides from Pay.com's API, never from
 * this request.
 */

use PayCom\PrestaShop\Checkout\ReturnHandler;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsReturnModuleFrontController extends ModuleFrontController
{
    /** @var Pay_com_payments */
    public $module;

    /** @var bool */
    public $ssl = true;

    public function initContent(): void
    {
        header('Cache-Control: no-store, private');
        $services = $this->module->services();
        [$where, $orderId, $message] = $services->returns()->handle((string) Tools::getValue('t', ''));
        $order = $orderId > 0 ? $services->backend()->load($orderId) : null;
        if ($where === ReturnHandler::CONFIRMATION && $order !== null) {
            $services->cartRestorer()->releaseCopies($order->id, $this->context);
            Tools::redirect($services->confirmationUrl($order));

            return;
        }
        if ($order !== null && PayCom\PrestaShop\Checkout\CartRestorer::visitorsOrder(new Order($order->id), $this->context)) {
            // Not paid: the shopper keeps a copy of the cart to pay again.
            $this->restoreCart($order->id);
        }
        if ($message !== '') {
            $this->errors[] = $this->module->l($message, 'return');
        }
        $this->redirectWithNotifications($where === ReturnHandler::CHECKOUT
            ? $this->context->link->getPageLink('order', true)
            : $this->context->link->getPageLink('cart', true, null, ['action' => 'show']));
    }

    private function restoreCart(int $orderId): void
    {
        $cookieCart = (int) PayCom\PrestaShop\Support\CookieValue::get($this->context->cookie, 'id_cart');
        if ($cookieCart > 0 && !Order::getIdByCartId($cookieCart)) {
            return;
        }
        $this->module->services()->cartRestorer()->restore($orderId, $this->context);
    }
}
