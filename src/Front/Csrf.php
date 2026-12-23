<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Front;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The storefront endpoints' CSRF token: random per visitor, kept in PrestaShop's encrypted cookie,
 * sent back in the X-Pay-Com-Token header. PrestaShop's static token is the same for every guest,
 * so it can't serve.
 */
final class Csrf
{
    private const COOKIE = 'pay_com_csrf';
    public const HEADER = 'HTTP_X_PAY_COM_TOKEN';

    public static function token(\Cookie $cookie): string
    {
        $token = \PayCom\PrestaShop\Support\CookieValue::get($cookie, self::COOKIE);
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            \PayCom\PrestaShop\Support\CookieValue::set($cookie, self::COOKIE, $token);
            $cookie->write();
        }

        return $token;
    }

    public static function valid(\Cookie $cookie): bool
    {
        $sent = (string) ($_SERVER[self::HEADER] ?? '');
        $token = \PayCom\PrestaShop\Support\CookieValue::get($cookie, self::COOKIE);

        return $token !== '' && $sent !== '' && hash_equals($token, $sent);
    }
}
