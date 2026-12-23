<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Pay.com didn't capture the hold. Thrown from actionOrderStatusUpdate it stops the state change
 * (the order stays authorized), and PrestaShop's order page shows its message.
 */
final class CaptureFailed extends \RuntimeException implements ModuleErrorInterface
{
    /** @var bool false: Pay.com didn't say, so the hold may be captured after all */
    public $refused;

    public function __construct(string $message, bool $refused)
    {
        parent::__construct($message);
        $this->refused = $refused;
    }
}
