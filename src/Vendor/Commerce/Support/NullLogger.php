<?php

declare (strict_types=1);
namespace PayCom\PrestaShop\Vendor\Commerce\Support;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class NullLogger implements Logger
{
    public function info(string $message, array $context = []): void
    {
    }
    public function warning(string $message, array $context = []): void
    {
    }
    public function error(string $message, array $context = []): void
    {
    }
}
