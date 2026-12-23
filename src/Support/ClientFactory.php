<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

use PayCom\PrestaShop\Vendor\Commerce\Api\Client;
use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Api\HttpTransport;
use PayCom\PrestaShop\Vendor\Commerce\Connect\ConnectClient;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\PaymentLink;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Pay.com API clients for a shop's active environment, for a given key (Connect, a typed key), and
 * the Connect client of the deployment's stack.
 */
class ClientFactory
{
    /** @var HttpTransport */
    private $transport;

    /** @var Settings */
    private $settings;

    public function __construct(HttpTransport $transport, Settings $settings)
    {
        $this->transport = $transport;
        $this->settings = $settings;
    }

    /**
     * @throws NotConfigured when the scope's environment has no key
     */
    public function forScope(Scope $scope): Client
    {
        $apiKey = $this->settings->apiKey($scope);
        if ($apiKey === '') {
            throw new NotConfigured('Pay.com is not connected for this shop.');
        }

        return new Client($this->transport, $apiKey, $this->settings->apiBaseUrl($scope), $this->userAgent());
    }

    /**
     * For something made earlier (an order's session, a saved card), in the environment it was made in:
     * the shop may have switched between sandbox and live since.
     *
     * @param string $environmentKey as Settings::environmentKey() gave it; '' is the scope's active one
     *
     * @throws NotConfigured when the shop has no key for that environment, or runs on another stack now
     */
    public function forEnvironment(string $environmentKey, Scope $scope): Client
    {
        if ($environmentKey === '') {
            return $this->forScope($scope);
        }
        [$stack, $environment] = array_pad(explode(':', $environmentKey, 2), 2, '');
        $apiKey = $stack === $this->settings->deployment()->stack()->name() && Environment::isValid($environment)
            ? $this->settings->credentials()->get($environment, Credentials::API_KEY, $scope)
            : '';
        if ($apiKey === '') {
            throw new NotConfigured('This shop has no Pay.com key for ' . $environmentKey . '.');
        }

        return $this->forKey($apiKey, $environment);
    }

    /** @throws NotConfigured */
    public function forLink(PaymentLink $link): Client
    {
        return $this->forEnvironment($link->environment, Scope::ofShop($link->shopId));
    }

    public function forKey(string $apiKey, string $environment): Client
    {
        return new Client($this->transport, $apiKey, $this->settings->deployment()->stack()->apiBaseUrl($environment), $this->userAgent());
    }

    public function connect(): ConnectClient
    {
        $deployment = $this->settings->deployment();

        return new ConnectClient($this->transport, $deployment->connectEndpoints(), $deployment->stack(), $this->userAgent());
    }

    public function userAgent(): string
    {
        return sprintf(
            'pay-com-prestashop/%s PrestaShop/%s PHP/%s',
            Settings::MODULE_VERSION,
            \defined('_PS_VERSION_') ? (string) \constant('_PS_VERSION_') : 'unknown',
            PHP_VERSION
        );
    }
}
