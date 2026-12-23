<?php

declare (strict_types=1);
namespace PayCom\PrestaShop\Vendor\Commerce\Support;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Takes saved payment method and token ids out of text that goes into logs or order notes, for
 * example an API error message that names the payment method it refused.
 */
final class Redact
{
    public static function text(string $text): string
    {
        return (string) preg_replace('/\b(pm|tok)_[A-Za-z0-9_]+/', '$1_…', $text);
    }
}
