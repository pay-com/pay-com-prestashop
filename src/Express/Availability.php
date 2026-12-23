<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Express;

use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Where the express buttons show: the placement is on in the settings, the shop is connected, and
 * the order can be made from what a wallet sheet gives. They hide when it can't: guest checkout off
 * for a visitor who isn't signed in, address or customer fields the merchant made required that no
 * wallet fills (company, VAT number, identification number, birthday...), catalog mode, a product
 * that can't be ordered or needs a customization.
 */
class Availability
{
    public const PRODUCT = 'product';
    public const CART = 'cart';
    public const MODAL = 'modal';

    /** The checkout page, above the shopper's details: the cart's session, as the payment form's. */
    public const CHECKOUT = 'checkout';

    private const SETTINGS = [
        self::PRODUCT => 'PAY_COM_EXPRESS_PRODUCT',
        self::CART => 'PAY_COM_EXPRESS_CART',
        self::MODAL => 'PAY_COM_EXPRESS_MODAL',
        self::CHECKOUT => 'PAY_COM_EXPRESS_CHECKOUT',
    ];

    /** Address fields a wallet sheet fills. */
    private const WALLET_ADDRESS_FIELDS = ['firstname', 'lastname', 'address1', 'address2', 'city', 'postcode', 'id_country', 'id_state', 'phone', 'phone_mobile', 'alias'];

    /** Customer fields the module fills for a guest. */
    private const GUEST_FIELDS = ['firstname', 'lastname', 'email', 'passwd', 'newsletter', 'optin'];

    /** @var Settings */
    private $settings;

    /** @var array<string, array<int, string>>|null */
    private $required;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public static function isPlacement(string $placement): bool
    {
        return isset(self::SETTINGS[$placement]);
    }

    public function enabled(string $placement, \Context $context): bool
    {
        if (!self::isPlacement($placement) || \Configuration::get('PS_CATALOG_MODE')) {
            return false;
        }
        $scope = Scope::shop((int) $context->shop->id, (int) $context->shop->id_shop_group);

        return $this->settings->isConfigured($scope) && $this->settings->flag(self::SETTINGS[$placement], $scope) && $this->blocked($context) === null;
    }

    /** Whether the product page shows the buttons for this product. */
    public function productAllowed(int $productId, \Context $context): bool
    {
        if ($productId <= 0) {
            return false;
        }
        $product = new \Product($productId, false, (int) $context->language->id, (int) $context->shop->id);

        return \Validate::isLoadedObject($product) && $product->active && $product->available_for_order
            && \Product::getRequiredCustomizableFieldsStatic($productId) === [];
    }

    /** Why an order can't be made from a wallet sheet here, or null. */
    public function blocked(\Context $context): ?string
    {
        $customer = $context->customer;
        $signedIn = $customer instanceof \Customer && \Validate::isLoadedObject($customer) && $customer->isLogged();
        if (!$signedIn && !\Configuration::get('PS_GUEST_CHECKOUT_ENABLED')) {
            return 'sign_in';
        }
        if (array_diff($this->required('Address'), self::WALLET_ADDRESS_FIELDS) !== []) {
            return 'address_fields';
        }
        if (!$signedIn && array_diff($this->required('Customer'), self::GUEST_FIELDS) !== []) {
            return 'customer_fields';
        }

        return null;
    }

    /** The merchant made the phone number required: the sheet asks for it. */
    public function asksPhone(): bool
    {
        return array_intersect($this->required('Address'), ['phone', 'phone_mobile']) !== [];
    }

    /**
     * @return array<int, string>
     */
    private function required(string $object): array
    {
        if ($this->required === null) {
            $this->required = [];
            $rows = \Db::getInstance()->executeS('SELECT object_name, field_name FROM `' . _DB_PREFIX_ . 'required_field`');
            foreach (\is_array($rows) ? $rows : [] as $row) {
                $this->required[(string) $row['object_name']][] = (string) $row['field_name'];
            }
        }

        return $this->required[$object] ?? [];
    }
}
