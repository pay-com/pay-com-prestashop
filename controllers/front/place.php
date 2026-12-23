<?php

/**
 * POST module/pay_com_payments/place: Place order. PrestaShop's validateOrder() creates the order in
 * "Awaiting Pay.com payment" (nothing is charged), and the shown session is PATCHed to it. Only then
 * does the browser pay, and the server decides at the return URL.
 *
 * `method` is the payment method the page pays with (its payment option, or its row of the list),
 * which the order's payment names. A wallet's order is placed only from its own button (`button`:
 * the SDK's beforePay): its sheet opens only inside that tap, so Place order can't pay it.
 */

use PayCom\PrestaShop\Checkout\PaymentOptions;
use PayCom\PrestaShop\Front\JsonController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsPlaceModuleFrontController extends JsonController
{
    protected function handle(): array
    {
        $method = PaymentOptions::placedMethod(
            $this->input('method'),
            $this->input('button') === '1',
            $this->module->l('Use the %s button to pay.', 'place')
        );
        $answer = $this->module->services()->placement()->place(
            $this->context,
            $this->cartToPay(),
            $this->input('session_id'),
            // A saved card is the card option's.
            $method === '' || $method === 'card' ? $this->input('saved_card') : '',
            PayCom\PrestaShop\Checkout\SessionStore::SLOT_CART,
            PaymentOptions::paymentName((string) $this->module->displayName, $method, PaymentOptions::names($this->module))
        );

        return [200, $answer];
    }

    /**
     * The visitor's cart; or, when PrestaShop already let go of it because this page ordered it,
     * the cart of the order the page placed (theirs, checked by the customer in their cookie).
     */
    private function cartToPay(): int
    {
        $cartId = $this->cookieCartId;
        $placedId = (int) $this->input('order_id');
        if ($placedId <= 0) {
            return $cartId;
        }
        $current = $cartId > 0 ? new Cart($cartId) : null;
        $stillShopping = $current !== null && Validate::isLoadedObject($current) && !$current->orderExists() && $current->nbProducts() > 0;
        if ($stillShopping) {
            // The cart changed meanwhile (a copy was given back): that's the one to order.
            return $cartId;
        }
        $placed = new Order($placedId);
        if (Validate::isLoadedObject($placed) && $placed->module === $this->module->name
            && (int) $placed->id_customer === (int) ($this->context->customer->id ?? 0)
        ) {
            return (int) $placed->id_cart;
        }

        return $cartId;
    }
}
