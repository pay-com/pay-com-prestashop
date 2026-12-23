<?php

declare (strict_types=1);
namespace PayCom\PrestaShop\Vendor\Commerce\Api;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * No response arrived. The request may or may not have reached Pay.com, so callers retry
 * with the same idempotency key, never with a new one. See also UnknownOutcomeException.
 */
class TransportException extends \RuntimeException
{
}
