<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Connect;

use PayCom\PrestaShop\Config\Scope;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The addresses Connect and the webhook endpoint are set up for: the shop's (or, for all shops,
 * the default shop's) base URL, its webhook front controller, and the back office's return route.
 */
interface ShopUrls
{
    public function siteUrl(Scope $scope): string;

    /** host and path of the site URL: what a key and an endpoint record they were set up on */
    public function siteKey(Scope $scope): string;

    public function webhookUrl(Scope $scope): string;

    public function connectReturnUrl(): string;
}
