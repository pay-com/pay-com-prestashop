<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Express;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The buttons' session can't pay this order (expired, replaced): the page starts them again. */
final class ExpressRestart extends \RuntimeException
{
}
