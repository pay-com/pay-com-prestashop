<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

use PayCom\PrestaShop\Vendor\Commerce\Api\Stack;
use PayCom\PrestaShop\Vendor\Commerce\Connect\ConnectEndpoints;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What only the shop's files can set, never the back office or the database: another sign-in service
 * and another SDK URL, for development and tests. Constants in config/defines_custom.inc.php:
 *
 *     define('PAY_COM_CONNECT_ISSUER', 'http://localhost:8892');
 *     define('PAY_COM_SDK_URL', 'https://example.test/sdk.js');
 */
class Deployment
{
    /** @var array<string, mixed> */
    private $values;

    /**
     * @param array<string, mixed>|null $values for tests; the constants otherwise
     */
    public function __construct(?array $values = null)
    {
        $this->values = $values ?? [
            'connect_issuer' => \defined('PAY_COM_CONNECT_ISSUER') ? \constant('PAY_COM_CONNECT_ISSUER') : '',
            'sdk_url' => \defined('PAY_COM_SDK_URL') ? \constant('PAY_COM_SDK_URL') : '',
        ];
    }

    public function stack(): Stack
    {

        return Stack::production();
    }

    public function connectEndpoints(): ConnectEndpoints
    {
        $issuer = (string) ($this->values['connect_issuer'] ?? '');

        return new ConnectEndpoints($issuer !== '' ? $issuer : $this->stack()->issuer());
    }

    public function connectAvailable(): bool
    {
        return (string) ($this->values['connect_issuer'] ?? '') !== '' || $this->stack()->connectAvailable();
    }

    public function sdkUrlOverride(): string
    {
        return (string) ($this->values['sdk_url'] ?? '');
    }
}
