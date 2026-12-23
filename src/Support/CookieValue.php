<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** PrestaShop's cookie keeps its values behind __get() and __set(). */
final class CookieValue
{
    public static function get(\Cookie $cookie, string $key): string
    {
        $value = $cookie->__isset($key) ? $cookie->__get($key) : '';

        return is_scalar($value) ? (string) $value : '';
    }

    public static function set(\Cookie $cookie, string $key, string $value): void
    {
        $cookie->__set($key, $value);
    }

    public static function forget(\Cookie $cookie, string $key): void
    {
        $cookie->__unset($key);
    }
}
