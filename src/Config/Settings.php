<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Api\NoKeyReason;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\PaymentMethods;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The module's settings, per scope (all shops or one shop), on top of Credentials. Every reader
 * takes the shop the order, cart or request belongs to.
 */
class Settings
{
    public const MODULE_NAME = 'pay_com_payments';
    /** Also config.xml's; a version that adds a hook or a column has an upgrade script (upgrade/). */
    public const MODULE_VERSION = '1.0.0';

    public const CAPTURE_AUTOMATIC = 'automatic';
    public const CAPTURE_MANUAL = 'manual';

    public const FORM_DROP_IN = 'dropin';
    public const FORM_FIELDS = 'fields';

    public const SAVE_OFF = 'off';
    public const SAVE_OPTIONAL = 'optional';

    /** Each payment method a payment option of its own, or one option with the methods listed inside. */
    public const LAYOUT_SEPARATE = 'separate';
    public const LAYOUT_TOGETHER = 'together';

    /** Non-secret settings and their defaults. */
    public const DEFAULTS = [
        'PAY_COM_CAPTURE' => self::CAPTURE_AUTOMATIC,
        'PAY_COM_CAPTURE_ON_SHIPPING' => '0',
        'PAY_COM_FORM' => self::FORM_FIELDS,
        'PAY_COM_METHODS_LAYOUT' => self::LAYOUT_SEPARATE,
        'PAY_COM_WALLETS_IN_LIST' => '1',
        'PAY_COM_METHODS_OFF' => '',
        'PAY_COM_SAVED_CARDS' => '1',
        'PAY_COM_EXPRESS_PRODUCT' => '1',
        'PAY_COM_EXPRESS_CART' => '1',
        'PAY_COM_EXPRESS_MODAL' => '1',
        'PAY_COM_EXPRESS_CHECKOUT' => '1',
        'PAY_COM_REFERENCE_PREFIX' => '',
        'PAY_COM_TITLE' => 'Pay by card or wallet',
        'PAY_COM_CARD_TITLE' => 'Credit or debit card',
        'PAY_COM_DEBUG' => '0',
    ];

    /** @var ConfigStore */
    private $config;

    /** @var Credentials */
    private $credentials;

    /** @var Deployment */
    private $deployment;

    public function __construct(ConfigStore $config, Credentials $credentials, Deployment $deployment)
    {
        $this->config = $config;
        $this->credentials = $credentials;
        $this->deployment = $deployment;
    }

    public function credentials(): Credentials
    {
        return $this->credentials;
    }

    public function deployment(): Deployment
    {
        return $this->deployment;
    }

    public function value(string $key, Scope $scope): string
    {
        $value = $this->config->get($key, $scope);
        if ($value === '' && \array_key_exists($key, self::DEFAULTS) && $this->config->own($key, $scope) === null) {
            return self::DEFAULTS[$key];
        }

        return $value;
    }

    public function save(string $key, string $value, Scope $scope): void
    {
        if (!\array_key_exists($key, self::DEFAULTS) && $key !== $this->sandboxKey()) {
            throw new \InvalidArgumentException('Unknown setting.');
        }
        $this->config->set($key, $value, $scope);
    }

    public function flag(string $key, Scope $scope): bool
    {
        return $this->value($key, $scope) === '1';
    }

    /** Sandbox mode, kept per stack (Pay.com's hosts). */
    public function sandboxKey(): string
    {
        return 'PAY_COM_' . strtoupper($this->deployment->stack()->name()) . '_SANDBOX';
    }

    public function environment(Scope $scope): string
    {
        $value = $this->config->get($this->sandboxKey(), $scope);
        if ($value === '' && $this->config->own($this->sandboxKey(), $scope) === null) {
            // New shops start in sandbox.
            return Environment::SANDBOX;
        }

        return $value === '0' ? Environment::LIVE : Environment::SANDBOX;
    }

    public function apiKey(Scope $scope): string
    {
        return $this->credentials->get($this->environment($scope), Credentials::API_KEY, $scope);
    }

    public function isConfigured(Scope $scope): bool
    {
        return $this->apiKey($scope) !== '';
    }

    /**
     * Why the shop can't take payments for want of a key (commerce-core's NoKeyReason constants): no key
     * at all, or Sandbox mode picks the environment that has none while the other one has a key.
     * Null when the active environment has a key.
     */
    public function noKeyReason(Scope $scope): ?string
    {
        return NoKeyReason::of(
            $this->environment($scope),
            $this->credentials->get(Environment::SANDBOX, Credentials::API_KEY, $scope) !== '',
            $this->credentials->get(Environment::LIVE, Credentials::API_KEY, $scope) !== ''
        );
    }

    public function apiBaseUrl(Scope $scope): string
    {
        return $this->deployment->stack()->apiBaseUrl($this->environment($scope));
    }

    public function sdkUrl(Scope $scope): string
    {
        $override = $this->deployment->sdkUrlOverride();

        return $override !== '' ? $override : $this->deployment->stack()->sdkUrl($this->environment($scope));
    }

    /** "production:sandbox", "production:live": where a saved card or a session was made. */
    public function environmentKey(Scope $scope): string
    {
        return $this->deployment->stack()->name() . ':' . $this->environment($scope);
    }

    public function captureAutomatically(Scope $scope): bool
    {
        return $this->value('PAY_COM_CAPTURE', $scope) !== self::CAPTURE_MANUAL;
    }

    public function captureOnShipping(Scope $scope): bool
    {
        return !$this->captureAutomatically($scope) && $this->flag('PAY_COM_CAPTURE_ON_SHIPPING', $scope);
    }

    /**
     * Secure card fields in the checkout's own style, next to the shop's own list of the session's
     * methods (the default), or Pay.com's drop-in. The checkout shows the drop-in on an SDK without
     * card fields either way.
     */
    public function paymentForm(Scope $scope): string
    {
        return $this->value('PAY_COM_FORM', $scope) === self::FORM_DROP_IN ? self::FORM_DROP_IN : self::FORM_FIELDS;
    }

    /** With card fields: each payment method is a payment option of its own (the default). */
    public function separateMethods(Scope $scope): bool
    {
        return $this->paymentForm($scope) === self::FORM_FIELDS && $this->value('PAY_COM_METHODS_LAYOUT', $scope) !== self::LAYOUT_TOGETHER;
    }

    /**
     * With card fields: Apple Pay and Google Pay are payment methods (options of their own, or rows of
     * the list), whose own button pays instead of Place order, with the details the shopper entered.
     */
    public function walletsInList(Scope $scope): bool
    {
        return $this->paymentForm($scope) === self::FORM_FIELDS && $this->flag('PAY_COM_WALLETS_IN_LIST', $scope);
    }

    /**
     * The payment methods whose option the merchant switched off (Your payment methods): Pay.com
     * types, and OTHER for "Other payment methods". Never the card's: its option holds the drop-in.
     *
     * @return string[]
     */
    public function methodsOff(Scope $scope): array
    {
        $off = [];
        foreach (explode(',', $this->value('PAY_COM_METHODS_OFF', $scope)) as $type) {
            $type = trim($type);
            if ($type !== PaymentMethods::CARD && PaymentMethods::isType($type)) {
                $off[$type] = true;
            }
        }

        return array_keys($off);
    }

    /**
     * A signed-in (not guest) customer may save the card with Pay.com's form only: it has its own "save
     * card" checkbox, and the session says whether they ticked it. Card fields show no checkbox, so
     * they never save one: with them, customers add cards in My account > Saved cards.
     */
    public function saveMode(Scope $scope, bool $registeredCustomer): string
    {
        if (!$registeredCustomer || !$this->flag('PAY_COM_SAVED_CARDS', $scope) || $this->paymentForm($scope) !== self::FORM_DROP_IN) {
            return self::SAVE_OFF;
        }

        return self::SAVE_OPTIONAL;
    }

    public function referencePrefix(Scope $scope): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_\-]/', '', $this->value('PAY_COM_REFERENCE_PREFIX', $scope));
    }

    public function debug(Scope $scope): bool
    {
        return $this->flag('PAY_COM_DEBUG', $scope);
    }
}
