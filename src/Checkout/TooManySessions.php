<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class TooManySessions extends \RuntimeException
{
}
