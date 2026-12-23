<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The session a shopper was shown, per slot: "cart" (the checkout and the cart's express buttons,
 * by cart id) or "express" (a product page's express purchase, by its own random owner key).
 */
interface SessionStore
{
    public const SLOT_CART = 'cart';
    public const SLOT_EXPRESS = 'express';

    public function get(string $slot, string $owner): ?StoredSession;

    public function put(string $slot, string $owner, StoredSession $session): void;

    public function forget(string $slot, string $owner): void;

    /** Forgets a session wherever it is stored (it was blocked or paid). */
    public function forgetSession(string $sessionId): void;
}
