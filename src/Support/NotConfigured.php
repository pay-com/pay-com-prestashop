<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The shop has no Pay.com key for its active environment. */
final class NotConfigured extends \RuntimeException
{
}
