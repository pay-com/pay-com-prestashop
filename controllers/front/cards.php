<?php

/**
 * My account > Saved cards (module/pay_com_payments/cards): the signed-in customer's cards, checked with
 * Pay.com first, with Delete, and Add a card on a setup session (nothing is charged). The JSON
 * actions (setup, save, delete) are POST with the visitor's CSRF token.
 */

use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Front\Csrf;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsCardsModuleFrontController extends ModuleFrontController
{
    /** @var Pay_com_payments */
    public $module;

    /** @var bool */
    public $auth = true;

    /** @var string */
    public $authRedirection = 'module-pay_com_payments-cards';

    /** @var bool */
    public $ssl = true;

    public function postProcess(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return;
        }
        $customer = $this->context->customer;
        if (!$customer instanceof Customer || !$customer->isLogged() || $customer->is_guest || !Csrf::valid($this->context->cookie)) {
            $this->json(403, ['error' => 'Please sign in again.']);
        }
        $services = $this->module->services();
        $scope = $this->module->scope($this->context);
        $cards = $services->savedCards();
        try {
            switch ((string) Tools::getValue('action', '')) {
                case 'setup':
                    $this->json(200, $services->setupSessions()->forCustomer((int) $customer->id, $scope));
                    // no break: json() exits
                case 'save':
                    $saved = $services->setupSessions()->save((int) $customer->id, $scope, (string) Tools::getValue('session_id', ''));
                    $this->json($saved ? 200 : 409, $saved
                        ? ['saved' => true, 'redirect' => $this->context->link->getModuleLink('pay_com_payments', 'cards', [], true)]
                        : ['error' => $this->module->l('No card was saved. Please try again.', 'cards')]);
                    // no break
                case 'delete':
                    $deleted = $cards->delete((string) Tools::getValue('card', ''), (int) $customer->id, $scope);
                    $this->json($deleted ? 200 : 404, ['deleted' => $deleted]);
                    // no break
                default:
                    $this->json(400, ['error' => 'Unknown action.']);
            }
        } catch (PayCom\PrestaShop\Checkout\TooManySessions $e) {
            $this->json(429, ['error' => $e->getMessage()]);
        } catch (Exception $e) {
            $services->logger()->error('Pay.com saved cards request failed', ['error' => get_class($e)]);
            $this->json(500, ['error' => $this->module->l('Something went wrong. Please try again.', 'cards')]);
        }
    }

    public function initContent(): void
    {
        parent::initContent();
        $customer = $this->context->customer;
        $scope = $this->module->scope($this->context);
        $cards = $this->module->services()->savedCards();
        $cards->sync((int) $customer->id, $scope);
        $settings = $this->module->services()->settings();
        $this->context->smarty->assign([
            'pay_com_cards' => $cards->shown((int) $customer->id, $scope),
            'pay_com_can_add' => $settings->isConfigured($scope) && $settings->flag('PAY_COM_SAVED_CARDS', $scope),
            // Only Pay.com's form asks to save the card when paying; card fields never save one.
            'pay_com_save_when_paying' => $settings->saveMode($scope, true) === Settings::SAVE_OPTIONAL,
        ]);
        Media::addJsDef(['payComCards' => [
            'url' => $this->context->link->getModuleLink('pay_com_payments', 'cards', [], true),
            'token' => Csrf::token($this->context->cookie),
            'sdkUrl' => $settings->sdkUrl($scope),
            'locale' => (string) $this->context->language->locale,
            'i18n' => [
                'failed' => $this->module->l('The card was not saved. Please try again.', 'cards'),
                'unavailable' => $this->module->l('Pay.com could not be loaded. Please reload the page.', 'cards'),
                'confirmDelete' => $this->module->l('Delete this card?', 'cards'),
            ],
        ]]);
        $this->registerJavascript('pay-com-lib', 'modules/pay_com_payments/views/js/lib/pay-com-commerce-checkout.js', ['priority' => 300, 'version' => Settings::MODULE_VERSION]);
        $this->registerJavascript('pay-com-cards', 'modules/pay_com_payments/views/js/cards.js', ['priority' => 310, 'version' => Settings::MODULE_VERSION]);
        $this->registerStylesheet('pay-com-checkout', 'modules/pay_com_payments/views/css/checkout.css', ['version' => Settings::MODULE_VERSION]);
        $this->setTemplate('module:pay_com_payments/views/templates/front/cards.tpl');
    }

    /**
     * @return array<string, mixed>
     */
    public function getBreadcrumbLinks(): array
    {
        $breadcrumb = parent::getBreadcrumbLinks();
        $breadcrumb['links'][] = $this->addMyAccountToBreadcrumb();
        $breadcrumb['links'][] = ['title' => $this->module->l('Saved cards', 'cards'), 'url' => $this->context->link->getModuleLink('pay_com_payments', 'cards', [], true)];

        return $breadcrumb;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
        exit;
    }
}
