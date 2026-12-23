<?php

/**
 * Pay.com for PrestaShop 8 and 9: the PrestaShop adapter around pay-com/commerce-core and
 *
 * @pay-com/commerce-checkout (README.md). The order exists before the payment, and only the
 * server decides it is paid.
 */

use PayCom\PrestaShop\Checkout\CartContext;
use PayCom\PrestaShop\Checkout\Placement;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Front\Csrf;
use PayCom\PrestaShop\Install\Installer;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Services;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_')) {
    exit;
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

class Pay_com_payments extends PaymentModule
{
    /** Pages with express buttons: the product page, the cart, and those whose add-to-cart modal has them. */
    private const EXPRESS_PAGES = ['product', 'cart', 'index', 'category', 'search', 'best-sales', 'new-products', 'prices-drop', 'manufacturer', 'supplier'];

    /** @var Services|null */
    private $services;

    public function __construct()
    {
        $this->name = 'pay_com_payments';
        $this->tab = 'payments_gateways';
        $this->version = Settings::MODULE_VERSION;
        $this->author = 'Pay.com';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        $this->bootstrap = true;
        $this->controllers = ['session', 'place', 'return', 'webhook', 'cron', 'express', 'cards', 'applepay'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->tabs = [
            [
                // PayDotCom: PrestaShop changes this name's case and reads only letters back from it (README.md).
                'class_name' => 'AdminPayDotComConfiguration',
                'route_name' => 'pay_com_payments_configuration',
                // Payment > Pay.com in the menu (shops installed hidden get it from upgrade/upgrade-0.1.1.php).
                'visible' => true,
                'parent_class_name' => 'AdminParentPayment',
                'name' => 'Pay.com',
            ],
        ];

        parent::__construct();

        $this->displayName = $this->l('Pay.com');
        $this->description = $this->l('Cards, wallets and local payment methods with Pay.com.');
        $this->confirmUninstall = $this->l('The orders\' Pay.com payments and the customers\' saved cards are kept for a reinstall; settings and keys are deleted. Disconnect first to revoke the key and delete the webhook endpoint at Pay.com.');
    }

    public function services(): Services
    {
        if ($this->services === null) {
            $this->services = new Services($this);
        }

        return $this->services;
    }

    public function install(): bool
    {
        return parent::install() && (new Installer($this))->install();
    }

    public function uninstall(): bool
    {
        return (new Installer($this))->uninstall() && parent::uninstall();
    }

    public function getContent(): void
    {
        Tools::redirectAdmin(
            PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance()->get('router')->generate('pay_com_payments_configuration')
        );
    }

    /** The shop scope of the current request. */
    public function scope(?Context $context = null): Scope
    {
        $shop = ($context ?? $this->context)->shop;

        return $shop instanceof Shop && $shop->id ? Scope::shop((int) $shop->id, (int) $shop->id_shop_group) : Scope::all();
    }

    /** Pay.com can take this cart: a key for the shop's environment, and a currency the module allows. */
    public function isUsableForCart(Cart $cart): bool
    {
        if (!$this->active || !$this->services()->settings()->isConfigured(Placement::scopeOf($cart))) {
            return false;
        }
        $currencies = $this->getCurrency((int) $cart->id_currency);
        foreach (is_array($currencies) ? $currencies : [] as $currency) {
            if ((int) $currency['id_currency'] === (int) $cart->id_currency) {
                return true;
            }
        }

        return false;
    }

    /** The cart, in minor units of its currency, and whose it is. */
    public function cartContext(Cart $cart, Context $context): CartContext
    {
        $currency = new Currency((int) $cart->id_currency);
        $customer = $context->customer;
        $customerId = $customer instanceof Customer && Validate::isLoadedObject($customer) ? (int) $customer->id : 0;
        $registered = $customerId > 0 && !(bool) $customer->is_guest && $customer->isLogged();
        $total = sprintf('%.6F', (float) $cart->getOrderTotal(true, Cart::BOTH));

        return new CartContext(
            (int) $cart->id,
            Placement::scopeOf($cart),
            PayCom\PrestaShop\Vendor\Commerce\Support\Money::roundToMinorUnits($total, (string) $currency->iso_code),
            (string) $currency->iso_code,
            $customerId,
            $registered,
            $this->services()->customerReference()->current($customerId, $registered, $context->cookie)
        );
    }

    /**
     * The payment step's options (Checkout\PaymentOptions): with card fields and "Each payment method
     * is its own option", the card's, one for each method of the Pay.com account and "Other payment
     * methods"; otherwise one option with the whole form. Every option pays the cart's one session;
     * views/js/checkout.js hides those whose method the session doesn't offer.
     *
     * @param array<string, mixed> $params
     *
     * @return PaymentOption[]
     */
    public function hookPaymentOptions(array $params): array
    {
        $cart = $params['cart'] ?? null;
        if (!$cart instanceof Cart || !$this->isUsableForCart($cart)) {
            return [];
        }
        $services = $this->services();
        $settings = $services->settings();
        $scope = Placement::scopeOf($cart);
        $separate = $settings->separateMethods($scope);
        $types = PayCom\PrestaShop\Checkout\PaymentOptions::types(
            $separate,
            $settings->walletsInList($scope),
            $separate ? $services->accountMethods()->offered($scope) : [],
            $settings->methodsOff($scope)
        );
        $names = PayCom\PrestaShop\Checkout\PaymentOptions::names($this);
        $cards = $services->savedCards()->forCheckout($this->context);
        $action = $this->context->link->getModuleLink($this->name, 'place', [], true);
        $options = [];
        foreach ($types as $option) {
            $type = $option['type'];
            if ($type === PayCom\PrestaShop\Checkout\PaymentOptions::ALL) {
                $title = $settings->value('PAY_COM_TITLE', $scope);
            } elseif ($type === 'card') {
                $title = $settings->value('PAY_COM_CARD_TITLE', $scope);
            } else {
                $title = PayCom\PrestaShop\Checkout\PaymentOptions::name($type, $names);
            }
            $this->context->smarty->assign([
                'pay_com_option' => $type,
                'pay_com_wallet' => $option['wallet'],
                'pay_com_main' => $type === PayCom\PrestaShop\Checkout\PaymentOptions::ALL || $type === 'card',
                'pay_com_form' => $settings->paymentForm($scope),
                'pay_com_cards' => $type === PayCom\PrestaShop\Checkout\PaymentOptions::ALL || $type === 'card' ? $cards : [],
                'pay_com_action' => $action,
            ]);
            $payment = new PaymentOption();
            $payment->setModuleName($this->name)
                ->setCallToActionText($title !== '' ? $title : (string) $this->displayName)
                // A wallet pays with its own button: PrestaShop hides Place order while it is picked.
                ->setBinary($option['wallet'])
                ->setForm($this->fetch('module:pay_com_payments/views/templates/front/payment-form.tpl'));
            // The method's logo next to its title (views/css/checkout.css sizes it).
            $logo = PayCom\PrestaShop\Checkout\PaymentOptions::logoFile($type);
            if ($logo !== null && is_file(__DIR__ . '/views/img/logos/' . $logo)) {
                $payment->setLogo($this->getPathUri() . 'views/img/logos/' . $logo);
            }
            $options[] = $payment;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionFrontControllerSetMedia(array $params): void
    {
        $controller = $this->context->controller;
        $page = $controller instanceof FrontController ? (string) $controller->php_self : '';
        if ($page === 'order') {
            $this->addCheckoutAssets();
            $this->addExpressAssets($page);
        } elseif (in_array($page, self::EXPRESS_PAGES, true)) {
            $this->addExpressAssets($page);
        }
        if ($this->active) {
            $this->cronFallback();
        }
    }

    /**
     * Gives a visitor whose cart became an unpaid Pay.com order a copy of it.
     *
     * @param array<string, mixed> $params
     */
    public function hookActionFrontControllerInitBefore(array $params): void
    {
        $controller = $params['controller'] ?? null;
        // The module's own endpoints work on the ordered cart; the express buttons start again on a
        // copy of it, as the cart page would show.
        if ($controller instanceof ModuleFrontController && $controller->module instanceof Module && $controller->module->name === $this->name
            && !$controller instanceof Pay_com_paymentsExpressModuleFrontController
        ) {
            return;
        }
        if ($controller instanceof FrontController && in_array((string) $controller->php_self, ['order-confirmation', 'guest-tracking'], true)) {
            return;
        }
        try {
            $this->services()->cartRestorer()->restoreIfUnpaid($this->context);
        } catch (Exception $e) {
            $this->services()->logger()->warning('Could not give the shopper their cart back', ['error' => get_class($e)]);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionEmailSendBefore(array $params): bool
    {
        return $this->services()->heldMail()->intercept($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookDisplayPaymentReturn(array $params): string
    {
        $order = $params['order'] ?? null;
        if (!$order instanceof Order || $order->module !== $this->name) {
            return '';
        }
        $link = $this->services()->links()->find(PayCom\PrestaShop\Checkout\CartRestorer::firstOrderOf((int) $order->id_cart));
        $state = $link !== null ? $link->paymentState : PaymentLink::STATE_PENDING;
        if ($state === PaymentLink::STATE_PENDING && $link !== null && $link->inProgressSince !== null) {
            $state = 'in_progress';
        }
        $this->context->smarty->assign(['pay_com_state' => $state, 'pay_com_reference' => (string) $order->reference]);

        return $this->fetch('module:pay_com_payments/views/templates/hook/payment-return.tpl');
    }

    /**
     * My account: the link to the saved cards.
     *
     * @param array<string, mixed> $params
     */
    public function hookDisplayCustomerAccount(array $params): string
    {
        $scope = $this->scope();
        $settings = $this->services()->settings();
        if (!$this->active || !$settings->isConfigured($scope) || !$settings->flag('PAY_COM_SAVED_CARDS', $scope)) {
            return '';
        }
        $this->context->smarty->assign('pay_com_cards_url', $this->context->link->getModuleLink($this->name, 'cards', [], true));

        return $this->fetch('module:pay_com_payments/views/templates/hook/customer-account.tpl');
    }

    /**
     * Capture on shipping, and what cancelling means for the payment (Order\\OrderEvents).
     *
     * @param array<string, mixed> $params
     */
    public function hookActionOrderStatusUpdate(array $params): void
    {
        $state = $params['newOrderStatus'] ?? null;
        if ($state instanceof OrderState) {
            $this->services()->orderEvents()->beforeStateChange((int) ($params['id_order'] ?? 0), (int) $state->id);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $this->services()->orderEvents()->afterStateChange((int) ($params['id_order'] ?? 0));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookActionObjectOrderUpdateAfter(array $params): void
    {
        $order = $params['object'] ?? null;
        if ($order instanceof Order && $order->module === $this->name) {
            $this->services()->orderEvents()->orderSaved((int) $order->id);
        }
    }

    /**
     * A credit slip (partial or standard refund) refunds its amount at Pay.com, unless the merchant
     * ticked "Generate a voucher" on PrestaShop's refund form: the customer gets the voucher then.
     *
     * @param array<string, mixed> $params
     */
    public function hookActionOrderSlipAdd(array $params): void
    {
        $order = $params['order'] ?? null;
        if ($order instanceof Order) {
            $form = Tools::getValue('cancel_product');
            $this->services()->orderEvents()->slipAdded((int) $order->id, is_array($form) && !empty($form['voucher']));
        }
    }

    /**
     * The Pay.com block on the order page.
     *
     * @param array<string, mixed> $params
     */
    public function hookDisplayAdminOrderSide(array $params): string
    {
        $orderId = (int) ($params['id_order'] ?? 0);
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }
        $actions = $this->services()->orderActions();
        $link = $this->services()->links()->find($actions->primaryOf($orderId));
        if ($link === null || !$link->hasSession()) {
            return '';
        }
        $refunds = [];
        foreach ($this->services()->refunds()->toCheck(array_unique([$orderId, $link->orderId])) as $refund) {
            $refunds[] = [
                'amount' => PayCom\PrestaShop\Webhook\RefundNotes::money($refund['amount'], $refund['currency']),
                'failed' => $refund['status'] === PayCom\PrestaShop\Order\Refunds::FAILED,
            ];
        }
        $labels = [
            PaymentLink::STATE_PENDING => $this->l('Waiting for the payment'),
            PaymentLink::STATE_PAID => $this->l('Paid'),
            PaymentLink::STATE_AUTHORIZED => $this->l('Authorized: to capture'),
            PaymentLink::STATE_PROCESSING => $this->l('Waiting for the funds to clear'),
            PaymentLink::STATE_REVIEW => $this->l('To review: accept or deny'),
            PaymentLink::STATE_FAILED => $this->l('Payment failed'),
            PaymentLink::STATE_CANCELLED => $this->l('Cancelled'),
        ];
        $buttons = ['refresh' => $this->l('Check with Pay.com')];
        if ($link->paymentState === PaymentLink::STATE_AUTHORIZED) {
            $buttons = ['capture' => $this->l('Capture'), 'void' => $this->l('Release authorization')] + $buttons;
        } elseif ($link->paymentState === PaymentLink::STATE_REVIEW) {
            $buttons = ['accept' => $this->l('Accept payment'), 'deny' => $this->l('Deny payment')] + $buttons;
        }
        $router = PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance()->get('router');
        $urls = [];
        foreach (array_keys($buttons) as $action) {
            $urls[$action] = $router->generate('pay_com_payments_order_action', ['orderId' => $orderId, 'action' => $action]);
        }
        $this->context->smarty->assign('pay_com', [
            'state_label' => $link->paymentState === PaymentLink::STATE_PENDING && $link->inProgressSince !== null
                ? $this->l('Payment still being processed')
                : $labels[$link->paymentState] ?? $link->paymentState,
            'refunds' => $refunds,
            'reference' => $link->reference,
            'payment' => $link->paymentId,
            'capture' => $link->captureChargeId,
            'session' => $link->sessionId,
            'environment' => $link->environment,
            'actions' => $buttons,
            'urls' => $urls,
            'token' => PayCom\PrestaShop\Controller\Admin\OrderController::token($orderId),
        ]);

        return $this->fetch('module:pay_com_payments/views/templates/hook/admin-order.tpl');
    }

    /**
     * PrestaShop's cronjobs module runs this every few minutes (getCronFrequency()).
     *
     * @param array<string, mixed> $params
     */
    public function hookActionCronJob(array $params = []): void
    {
        $this->services()->cron()->run();
    }

    /**
     * @return array{hour: int, day: int, month: int, day_of_week: int}
     */
    public function getCronFrequency(): array
    {
        return ['hour' => -1, 'day' => -1, 'month' => -1, 'day_of_week' => -1];
    }

    /** Without a cron: after a storefront answer was sent (PHP-FPM), at most every five minutes. */
    private function cronFallback(): void
    {
        if (!function_exists('fastcgi_finish_request') || !$this->services()->cron()->fallbackDue()) {
            return;
        }
        $cron = $this->services()->cron();
        register_shutdown_function(static function () use ($cron): void {
            fastcgi_finish_request();
            try {
                $cron->run();
            } catch (Throwable $e) {
                $cron->logger()->warning('The Pay.com cron fallback failed', ['error' => get_class($e)]);
            }
        });
    }

    /**
     * Apple Pay's domain association file at the root of the shop (a real file there wins: the web
     * server serves it before PrestaShop runs).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, array<string, mixed>>
     */
    public function hookModuleRoutes(array $params): array
    {
        return [
            'module-pay_com_payments-applepay' => [
                'controller' => 'applepay',
                'rule' => '.well-known/apple-developer-merchantid-domain-association',
                'keywords' => [],
                'params' => ['fc' => 'module', 'module' => $this->name, 'controller' => 'applepay'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookDisplayProductAdditionalInfo(array $params): string
    {
        $product = $params['product'] ?? null;
        $productId = 0;
        if (is_array($product) || $product instanceof ArrayAccess) {
            $productId = (int) ($product['id_product'] ?? $product['id'] ?? 0);
        } elseif ($product instanceof Product) {
            $productId = (int) $product->id;
        }

        return $this->expressButtons(PayCom\PrestaShop\Express\Availability::PRODUCT, $productId);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookDisplayExpressCheckout(array $params): string
    {
        return $this->expressButtons(PayCom\PrestaShop\Express\Availability::CART, 0);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookDisplayCartModalFooter(array $params): string
    {
        return $this->expressButtons(PayCom\PrestaShop\Express\Availability::MODAL, 0);
    }

    /**
     * The checkout page, above the shopper's details (the first step): express buttons whose sheet
     * collects them, and the order comes from the sheet. The payment form further down pays the
     * same session (the cart's).
     *
     * @param array<string, mixed> $params
     */
    public function hookDisplayPersonalInformationTop(array $params): string
    {
        $cart = $this->context->cart;
        if (!$cart instanceof Cart || !Validate::isLoadedObject($cart) || $cart->nbProducts() < 1 || !$this->isUsableForCart($cart)) {
            return '';
        }

        return $this->expressButtons(PayCom\PrestaShop\Express\Availability::CHECKOUT, 0);
    }

    private function expressButtons(string $placement, int $productId): string
    {
        try {
            $availability = $this->services()->expressAvailability();
            if (!$this->active || !$availability->enabled($placement, $this->context)
                || ($placement === PayCom\PrestaShop\Express\Availability::PRODUCT && !$availability->productAllowed($productId, $this->context))
            ) {
                return '';
            }
        } catch (Exception $e) {
            return '';
        }
        $terms = (int) Configuration::get('PS_CONDITIONS_CMS_ID');
        $this->context->smarty->assign([
            'pay_com_express_placement' => $placement,
            'pay_com_express_product' => $productId,
            'pay_com_express_terms' => Configuration::get('PS_CONDITIONS') && $terms > 0 ? $this->context->link->getCMSLink($terms) : '',
        ]);

        return $this->display(__FILE__, 'views/templates/hook/express.tpl');
    }

    /** The version is in the files' addresses: browsers fetch them again after an upgrade. */
    private function addExpressAssets(string $page): void
    {
        $scope = $this->scope();
        $settings = $this->services()->settings();
        $flags = ['product' => 'PAY_COM_EXPRESS_PRODUCT', 'cart' => 'PAY_COM_EXPRESS_CART', 'order' => 'PAY_COM_EXPRESS_CHECKOUT'];
        // The checkout page has no add-to-cart modal.
        $wanted = ($page !== 'order' && $settings->flag('PAY_COM_EXPRESS_MODAL', $scope)) || (isset($flags[$page]) && $settings->flag($flags[$page], $scope));
        if (!$this->active || !$wanted || !$settings->isConfigured($scope)) {
            return;
        }
        $this->context->controller->registerStylesheet('pay-com-checkout', 'modules/' . $this->name . '/views/css/checkout.css', ['version' => Settings::MODULE_VERSION]);
        $this->context->controller->registerJavascript('pay-com-lib', 'modules/' . $this->name . '/views/js/lib/pay-com-commerce-checkout.js', ['priority' => 300, 'version' => Settings::MODULE_VERSION]);
        $this->context->controller->registerJavascript('pay-com-express', 'modules/' . $this->name . '/views/js/express.js', ['priority' => 310, 'version' => Settings::MODULE_VERSION]);
        Media::addJsDef(['payComExpress' => [
            'url' => $this->context->link->getModuleLink($this->name, 'express', [], true),
            'token' => Csrf::token($this->context->cookie),
            'sdkUrl' => $settings->sdkUrl($scope),
            'locale' => (string) $this->context->language->locale,
            'i18n' => [
                'failed' => $this->l('Your payment was not completed. Please try again.'),
                'noShipping' => $this->l('We do not ship to this address.'),
                'orderFailed' => $this->l('Your order could not be placed. Please try again.'),
                'acceptTerms' => $this->l('Please accept the terms of service first.'),
            ],
        ]]);
    }

    private function addCheckoutAssets(): void
    {
        $scope = $this->scope();
        $settings = $this->services()->settings();
        if (!$this->active || !$settings->isConfigured($scope)) {
            return;
        }
        $this->context->controller->registerStylesheet('pay-com-checkout', 'modules/' . $this->name . '/views/css/checkout.css', ['version' => Settings::MODULE_VERSION]);
        $this->context->controller->registerJavascript('pay-com-lib', 'modules/' . $this->name . '/views/js/lib/pay-com-commerce-checkout.js', ['priority' => 300, 'version' => Settings::MODULE_VERSION]);
        $this->context->controller->registerJavascript('pay-com-checkout', 'modules/' . $this->name . '/views/js/checkout.js', ['priority' => 310, 'version' => Settings::MODULE_VERSION]);
        Media::addJsDef(['payComCheckout' => [
            'sessionUrl' => $this->context->link->getModuleLink($this->name, 'session', [], true),
            'placeUrl' => $this->context->link->getModuleLink($this->name, 'place', [], true),
            'token' => Csrf::token($this->context->cookie),
            'sdkUrl' => $settings->sdkUrl($scope),
            'form' => $settings->paymentForm($scope),
            // Each method an option of its own ("separate"), or listed inside one ("together").
            'layout' => $settings->separateMethods($scope) ? Settings::LAYOUT_SEPARATE : Settings::LAYOUT_TOGETHER,
            'walletsInList' => $settings->walletsInList($scope),
            // Switched off: never shown, not even under "Other payment methods".
            'methodsOff' => $settings->methodsOff($scope),
            // The wallet sheet's total line.
            'label' => (string) Configuration::get('PS_SHOP_NAME'),
            // commerce-checkout's method logos, for the rows of the card fields' list.
            'logos' => $this->getPathUri() . 'views/img/logos',
            'locale' => (string) $this->context->language->locale,
            // What a payment method's own inputs start with (an email, a phone), when it asks for them.
            'prefill' => $this->checkoutPrefill(),
            'i18n' => [
                'unavailable' => $this->l('Pay.com could not be loaded. Please reload the page or choose another payment method.'),
                'failed' => $this->l('Your payment was not completed. Please try again.'),
                'card' => $this->l('Card'),
                'cardNumber' => $this->l('Card number'),
                'cardExpiry' => $this->l('Expiry date'),
                'cardCvc' => $this->l('Security code'),
                'redirectNotice' => $this->l('You will be sent to the provider to pay.'),
                'walletButton' => $this->l('Use the {name} button to pay.'),
                'acceptTerms' => $this->l('Please accept the terms of service first.'),
                // A payment method's own inputs (a BLIK code, a bank): {label} is the input's name
                // from Pay.com, {n} a number, {name} the method. Keep the braces as they are.
                'fieldRequired' => $this->l('{label} is required.'),
                'fieldInvalid' => $this->l('Enter a valid {label}.'),
                'fieldTooShort' => $this->l('{label} needs at least {n} characters.'),
                'fieldTooLong' => $this->l('{label} can have at most {n} characters.'),
                'fieldTooSmall' => $this->l('{label} must be {n} or more.'),
                'fieldTooLarge' => $this->l('{label} must be {n} or less.'),
                'fieldChoose' => $this->l('Choose…'),
                'checkFields' => $this->l('Check the {name} details.'),
            ],
        ]]);
    }

    /**
     * The checkout's customer and invoice address, for a payment method's inputs of the same name
     * (Checkout\PaymentOptions::prefill()). Only for the shopper's own page: never posted or logged.
     *
     * @return array<string, string>
     */
    private function checkoutPrefill(): array
    {
        $customer = $this->context->customer;
        $cart = $this->context->cart;
        $address = $cart instanceof Cart && (int) $cart->id_address_invoice > 0 ? new Address((int) $cart->id_address_invoice) : null;
        $known = $address !== null && Validate::isLoadedObject($address);

        return PayCom\PrestaShop\Checkout\PaymentOptions::prefill(
            $customer instanceof Customer ? (string) $customer->email : '',
            $known ? (string) $address->firstname : '',
            $known ? (string) $address->lastname : '',
            $known ? (string) ($address->phone_mobile ?: $address->phone) : '',
            $known ? (string) Country::getIsoById((int) $address->id_country) : ''
        );
    }
}
