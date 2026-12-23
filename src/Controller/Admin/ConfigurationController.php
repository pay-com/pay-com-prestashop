<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Controller\Admin;

use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\PrestaShop\Vendor\Commerce\Connect\ConnectException;
use PayCom\PrestaShop\Checkout\PaymentOptions;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PrestaShopBundle\Controller\Admin\FrameworkBundleAdminController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The module's back office page (Payment > Pay.com, or the module's Configure button): the account
 * per environment with Connect with Pay.com, the keys and webhook secrets typed by hand
 * (write-only), the settings (with the payment methods switched on or off at checkout), the
 * account's payment methods with Refresh, the Apple Pay domain and the cron. Everything is saved
 * for the shop picked in the back office's shop selector, or for all shops.
 */
class ConfigurationController extends FrameworkBundleAdminController
{
    private const TAB = 'AdminPayDotComConfiguration';
    private const CSRF = 'pay_com_payments_configuration';

    /** Settings the form saves, and how. */
    private const FORM = [
        'PAY_COM_CAPTURE' => [Settings::CAPTURE_AUTOMATIC, Settings::CAPTURE_MANUAL],
        'PAY_COM_CAPTURE_ON_SHIPPING' => 'flag',
        'PAY_COM_FORM' => [Settings::FORM_FIELDS, Settings::FORM_DROP_IN],
        'PAY_COM_METHODS_LAYOUT' => [Settings::LAYOUT_SEPARATE, Settings::LAYOUT_TOGETHER],
        'PAY_COM_WALLETS_IN_LIST' => 'flag',
        'PAY_COM_SAVED_CARDS' => 'flag',
        'PAY_COM_EXPRESS_PRODUCT' => 'flag',
        'PAY_COM_EXPRESS_CART' => 'flag',
        'PAY_COM_EXPRESS_MODAL' => 'flag',
        'PAY_COM_EXPRESS_CHECKOUT' => 'flag',
        'PAY_COM_REFERENCE_PREFIX' => 'text',
        'PAY_COM_TITLE' => 'text',
        'PAY_COM_CARD_TITLE' => 'text',
        'PAY_COM_DEBUG' => 'flag',
    ];

    /** Texts longer than the reference prefix's 16 characters. */
    private const TITLES = ['PAY_COM_TITLE', 'PAY_COM_CARD_TITLE'];

    public function indexAction(Request $request): Response
    {
        if (!$this->isGranted('read', self::TAB)) {
            return $this->redirect(\Context::getContext()->link->getAdminLink('AdminDashboard'));
        }
        $module = self::module();
        $services = $module->services();
        $settings = $services->settings();
        $credentials = $settings->credentials();
        $scope = self::scope();
        $connect = $services->connect();
        $accounts = [];
        foreach ([Environment::SANDBOX, Environment::LIVE] as $environment) {
            $connection = $credentials->connection($environment, $scope);
            $source = $credentials->keySource($environment, $scope);
            $accounts[$environment] = [
                'label' => $environment === Environment::LIVE ? 'Live' : 'Sandbox',
                'source' => $source,
                'inherited' => $source !== '' && !$credentials->ownedBy($environment, Credentials::API_KEY, $scope),
                'merchant' => \is_array($connection) ? (string) ($connection['merchant_name'] ?? $connection['merchantName'] ?? '') : '',
                'key_hint' => $credentials->hint($environment, Credentials::API_KEY, $scope),
                'unreadable' => $credentials->unreadable($environment, Credentials::API_KEY, $scope),
                'elsewhere' => $source !== '' && !$connect->keyConnectedHere($environment, $scope) && $credentials->keySite($environment, $scope) !== '',
                'key_site' => $credentials->keySite($environment, $scope),
                'webhook_endpoint' => $credentials->webhookEndpoint($environment, $scope),
                'webhook_secret_hint' => $credentials->hint($environment, Credentials::WEBHOOK_SECRET, $scope),
                'previous_secret_until' => $credentials->previousSecretUntil($environment, $scope),
            ];
        }
        $values = [];
        foreach (array_keys(self::FORM) as $key) {
            $values[$key] = $settings->value($key, $scope);
        }
        $noKey = $services->noKeyMessages()->forScope($settings, $scope);

        return $this->render('@Modules/pay_com_payments/views/templates/admin/configuration.html.twig', [
            'layoutTitle' => 'Pay.com',
            'enableSidebar' => false,
            'csrf' => self::CSRF,
            'scope' => $scope,
            'scope_label' => $scope->isAllShops() ? 'All shops' : (string) (new \Shop((int) $scope->shopId))->name,
            'group_context' => \Shop::isFeatureActive() && \Shop::getContext() === \Shop::CONTEXT_GROUP,
            'connect_available' => $settings->deployment()->connectAvailable(),
            'environment' => $settings->environment($scope),
            'sandbox_key' => $settings->sandboxKey(),
            'accounts' => $accounts,
            'values' => $values,
            'webhook_url' => $connect->webhookUrl($scope),
            'cron' => $services->cron()->status(),
            'apple_pay' => $services->applePayRegistration()->status($scope),
            'no_key' => $noKey,
            'account_methods' => self::accountMethods($scope, $noKey),
            'method_switches' => self::methodSwitches($scope),
        ]);
    }

    /**
     * "Your payment methods": the account's list in the active environment, when it was read, and
     * why the last read failed.
     *
     * @return array{types: string[]|null, names: string[], read_at: int, error: string|null, environment: string}
     */
    private static function accountMethods(Scope $scope, ?string $noKey): array
    {
        $module = self::module();
        $methods = $module->services()->accountMethods();
        $environment = $module->services()->settings()->environment($scope);
        $types = $noKey === null ? $methods->types($scope, $environment) : null;
        $translated = PaymentOptions::names($module);

        return [
            'types' => $types,
            'names' => array_map(static function (string $type) use ($translated): string {
                return PaymentOptions::name($type, $translated);
            }, $types ?? []),
            'read_at' => $noKey === null ? $methods->readAt($scope, $environment) : 0,
            'error' => $noKey === null ? $methods->lastErrorMessage($scope, $environment) : null,
            'environment' => $environment,
        ];
    }

    /**
     * The payment options the merchant can switch off: each method of the account (the wallets,
     * the active environment's list, those listed before) and "Other payment methods".
     *
     * @return array<string, array{name: string, on: bool, offered: bool}>
     */
    private static function methodSwitches(Scope $scope): array
    {
        $module = self::module();
        $services = $module->services();
        $methods = $services->accountMethods();
        $off = $services->settings()->methodsOff($scope);
        $offered = $methods->offered($scope);
        $translated = PaymentOptions::names($module);
        $switches = [];
        foreach (array_merge($methods->catalog($scope), [PaymentMethods::OTHER]) as $type) {
            $switches[$type] = [
                'name' => PaymentOptions::name($type, $translated),
                'on' => !\in_array($type, $off, true),
                'offered' => $type === PaymentMethods::OTHER || \in_array($type, $offered, true),
            ];
        }

        return $switches;
    }

    public function saveSettingsAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        $settings = self::module()->services()->settings();
        foreach (self::FORM as $key => $kind) {
            $value = (string) $request->request->get($key, '');
            if ($kind === 'flag') {
                $value = $value === '1' ? '1' : '0';
            } elseif (\is_array($kind)) {
                $value = \in_array($value, $kind, true) ? $value : $kind[0];
            } else {
                $value = trim(strip_tags(\Tools::substr($value, 0, \in_array($key, self::TITLES, true) ? 128 : 16)));
            }
            $settings->save($key, $value, $scope);
        }
        $settings->save('PAY_COM_METHODS_OFF', self::methodsOff($request, $settings->methodsOff($scope)), $scope);
        $live = (string) $request->request->get('environment', Environment::SANDBOX) === Environment::LIVE;
        if ($live && !self::liveAllowed($scope)) {
            $this->addFlash('error', 'Live mode needs a live key and the shop on HTTPS. The shop stays in sandbox.');
            $live = false;
        }
        $settings->save($settings->sandboxKey(), $live ? '0' : '1', $scope);
        // Switched to an environment whose payment methods were never read: read them now.
        $environment = $settings->environment($scope);
        $methods = self::module()->services()->accountMethods();
        if ($settings->isConfigured($scope) && $methods->types($scope, $environment) === null) {
            $methods->refresh($scope, $environment);
        }
        $this->addFlash('success', 'Settings saved.');

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    /**
     * The switched-off methods after the form: those the form listed and left unticked, and those
     * switched off before that the form didn't list (another environment's).
     *
     * @param string[] $before
     */
    private static function methodsOff(Request $request, array $before): string
    {
        $listed = array_filter(explode(',', (string) $request->request->get('methods_listed', '')), [PaymentMethods::class, 'isType']);
        $shown = $request->request->all()['methods_shown'] ?? [];
        $shown = \is_array($shown) ? array_map('strval', $shown) : [];
        $off = array_merge(array_diff($before, $listed), array_diff($listed, $shown));

        return implode(',', array_values(array_unique(array_filter($off, static function (string $type): bool {
            return $type !== PaymentMethods::CARD && PaymentMethods::isType($type);
        }))));
    }

    /** "Your payment methods": read the active environment's list from Pay.com again. */
    public function refreshAccountMethodsAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        $services = self::module()->services();
        $settings = $services->settings();
        $noKey = $services->noKeyMessages()->forScope($settings, $scope);
        if ($noKey !== null) {
            $this->addFlash('error', $noKey);

            return $this->redirectToRoute('pay_com_payments_configuration');
        }
        $environment = $settings->environment($scope);
        $methods = $services->accountMethods();
        if ($methods->refresh($scope, $environment)) {
            $this->addFlash('success', 'Your payment methods were read from Pay.com.');
        } else {
            $this->addFlash('error', sprintf('Your payment methods could not be read from Pay.com: %s The list is kept.', (string) $methods->lastErrorMessage($scope, $environment)));
        }

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    public function saveKeysAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        $environment = (string) $request->request->get('environment', '');
        if (!Environment::isValid($environment)) {
            return $this->redirectToRoute('pay_com_payments_configuration');
        }
        $services = self::module()->services();
        $key = trim((string) $request->request->get('api_key', ''));
        if ($key !== '') {
            $notice = $services->connect()->saveManualKey($environment, $key, $scope);
            $this->addFlash($notice['type'], $notice['message']);
        }
        $secret = trim((string) $request->request->get('webhook_secret', ''));
        if ($secret !== '') {
            // A secret typed by hand: the merchant manages the endpoint; the replaced one verifies another day.
            $services->credentials()->saveSecret($environment, Credentials::WEBHOOK_SECRET, $secret, $scope);
            $this->addFlash('success', 'The webhook signing secret was saved.');
        }

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    public function connectAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        try {
            return new RedirectResponse(self::module()->services()->connect()->start($scope, self::employeeId()));
        } catch (ConnectException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('pay_com_payments_configuration');
        }
    }

    /** Pay.com's sign-in sends the employee back here; the state is this request's CSRF check. */
    public function connectReturnAction(Request $request): RedirectResponse
    {
        if (!$this->isGranted('update', self::TAB)) {
            return $this->redirectToRoute('pay_com_payments_configuration');
        }
        $returned = [];
        foreach (['code', 'state', 'iss', 'error', 'error_description'] as $name) {
            if ($request->query->has($name)) {
                $returned[$name] = (string) $request->query->get($name);
            }
        }
        $notice = self::module()->services()->connect()->finish($returned, self::employeeId());
        $this->addFlash($notice['type'], $notice['message']);

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    public function disconnectAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        $notice = self::module()->services()->connect()->disconnect((string) $request->request->get('environment', ''), $scope);
        $this->addFlash($notice['type'], $notice['message']);

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    public function registerApplePayAction(Request $request): RedirectResponse
    {
        $scope = $this->writableScope($request);
        if ($scope instanceof RedirectResponse) {
            return $scope;
        }
        $notice = self::module()->services()->applePayRegistration()->register((string) $request->request->get('environment', ''), $scope);
        $this->addFlash($notice['type'], $notice['message']);

        return $this->redirectToRoute('pay_com_payments_configuration');
    }

    /**
     * @return Scope|RedirectResponse
     */
    private function writableScope(Request $request)
    {
        if (!$this->isGranted('update', self::TAB) || !$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_csrf'))) {
            $this->addFlash('error', 'You can\'t change these settings, or the page expired. Please try again.');

            return $this->redirectToRoute('pay_com_payments_configuration');
        }
        if (\Shop::isFeatureActive() && \Shop::getContext() === \Shop::CONTEXT_GROUP) {
            $this->addFlash('error', 'Pick one shop, or all shops, in the shop selector to change Pay.com settings.');

            return $this->redirectToRoute('pay_com_payments_configuration');
        }

        return self::scope();
    }

    private static function liveAllowed(Scope $scope): bool
    {
        $services = self::module()->services();

        return $services->credentials()->get(Environment::LIVE, Credentials::API_KEY, $scope) !== ''
            && strpos($services->connect()->webhookUrl($scope), 'https://') === 0;
    }

    private static function scope(): Scope
    {
        if (\Shop::isFeatureActive() && \Shop::getContext() === \Shop::CONTEXT_SHOP) {
            $shopId = (int) \Shop::getContextShopID();

            return Scope::shop($shopId, (int) \Shop::getGroupFromShop($shopId, true));
        }
        if (!\Shop::isFeatureActive()) {
            // One shop: its settings are all shops' settings.
            return Scope::all();
        }

        return Scope::all();
    }

    private static function employeeId(): int
    {
        $employee = \Context::getContext()->employee;

        return $employee instanceof \Employee ? (int) $employee->id : 0;
    }

    private static function module(): \Pay_com_payments
    {
        $module = \Module::getInstanceByName('pay_com_payments');
        if (!$module instanceof \Pay_com_payments) {
            throw new \RuntimeException('The Pay.com module is not installed.');
        }

        return $module;
    }
}
