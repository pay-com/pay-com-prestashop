<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Connect;

use PayCom\PrestaShop\Config\Scope;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class PsShopUrls implements ShopUrls
{
    /** @var callable(): string the back office's absolute URL of the Connect return route */
    private $returnUrl;

    public function __construct(callable $returnUrl)
    {
        $this->returnUrl = $returnUrl;
    }

    public function siteUrl(Scope $scope): string
    {
        $shop = new \Shop($scope->shopId ?? (int) \Configuration::get('PS_SHOP_DEFAULT'));
        // The shop's own address, whatever address this request came on.
        $secure = (bool) \Configuration::get('PS_SSL_ENABLED', null, null, (int) $shop->id);

        return ($secure ? 'https://' . $shop->domain_ssl : 'http://' . $shop->domain) . $shop->getBaseURI();
    }

    public function siteKey(Scope $scope): string
    {
        $url = $this->siteUrl($scope);

        return strtolower((string) parse_url($url, PHP_URL_HOST)) . (parse_url($url, PHP_URL_PORT) ? ':' . parse_url($url, PHP_URL_PORT) : '')
            . rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    public function webhookUrl(Scope $scope): string
    {
        $shopId = $scope->shopId ?? (int) \Configuration::get('PS_SHOP_DEFAULT');

        return (new \Link())->getModuleLink('pay_com_payments', 'webhook', [], true, null, $shopId);
    }

    public function connectReturnUrl(): string
    {
        return ($this->returnUrl)();
    }
}
