<?php

/**
 * POST module/pay_com_payments/session: the payment session for the visitor's cart (the checkout's payment
 * step mounts the Pay.com form on it). Reused while the cart, shopper, currency and save mode stay
 * the same; a new total is PATCHed.
 */

use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\PrestaShop\Checkout\SessionStore;
use PayCom\PrestaShop\Front\JsonController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsSessionModuleFrontController extends JsonController
{
    protected function handle(): array
    {
        $services = $this->module->services();
        $cart = $this->context->cart;
        if (!$cart instanceof Cart || !Validate::isLoadedObject($cart) || $cart->nbProducts() < 1) {
            // The cart became an order (Place order pressed): the page shows the session it has.
            $stored = $this->cookieCartId > 0 ? $services->sessions()->stored(SessionStore::SLOT_CART, (string) $this->cookieCartId) : null;
            if ($stored === null || !SessionLifetime::isFresh($stored->createdAt)) {
                return [409, ['error' => 'Your cart is empty.']];
            }

            return [200, self::answer($stored->sessionId, $stored->clientSecret, $services->sessions()::shown($stored), $this->module)];
        }
        $context = $this->module->cartContext($cart, $this->context);
        if (!$this->module->isUsableForCart($cart)) {
            return [409, ['error' => 'Pay.com is not available for this cart.']];
        }
        $shown = $services->sessions()->forCart($context);

        return [200, self::answer($shown['session_id'], $shown['client_secret'], $shown, $this->module)];
    }

    /**
     * @param array{total: string, currency: string, save_card: string} $shown
     *
     * @return array<string, mixed>
     */
    private static function answer(string $sessionId, string $secret, array $shown, Pay_com_payments $module): array
    {
        return [
            'sessionId' => $sessionId,
            'clientSecret' => $secret,
            'total' => $shown['total'],
            'currency' => strtoupper($shown['currency']),
            'saveCard' => $shown['save_card'],
        ];
    }
}
