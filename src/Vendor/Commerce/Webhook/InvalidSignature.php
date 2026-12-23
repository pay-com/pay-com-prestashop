<?php

declare (strict_types=1);
namespace PayCom\PrestaShop\Vendor\Commerce\Webhook;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class InvalidSignature extends \RuntimeException
{
}
