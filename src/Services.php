<?php

declare(strict_types=1);

namespace PayCom\PrestaShop;

use PayCom\PrestaShop\Vendor\Commerce\Support\Lock;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\RedactingLogger;
use PayCom\PrestaShop\Checkout\Attacher;
use PayCom\PrestaShop\Checkout\CartRestorer;
use PayCom\PrestaShop\Checkout\CustomerReference;
use PayCom\PrestaShop\Checkout\DbSessionStore;
use PayCom\PrestaShop\Checkout\Placement;
use PayCom\PrestaShop\Checkout\PsOrderFields;
use PayCom\PrestaShop\Checkout\ReturnHandler;
use PayCom\PrestaShop\Checkout\SessionLimit;
use PayCom\PrestaShop\Checkout\SessionService;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\Deployment;
use PayCom\PrestaShop\Config\PsConfigStore;
use PayCom\PrestaShop\Config\PsEncryptor;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\DbCartRestores;
use PayCom\PrestaShop\Order\DbLinkRepository;
use PayCom\PrestaShop\Order\HeldMail;
use PayCom\PrestaShop\Order\OrderStates;
use PayCom\PrestaShop\Order\PaymentReader;
use PayCom\PrestaShop\Order\PsOrderBackend;
use PayCom\PrestaShop\Order\PsOrderGateway;
use PayCom\PrestaShop\Order\SessionBlocker;
use PayCom\PrestaShop\Order\Settlement;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\FileLogger;
use PayCom\PrestaShop\Support\MysqlLock;
use PayCom\PrestaShop\Support\Transport;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The module's objects, built once per request. PrestaShop's front and legacy controllers have no
 * container of their own for modules, so the module wires itself here; the Symfony back office
 * controller uses the same.
 */
class Services
{
    /** @var array<string, object> */
    private $made = [];

    /** @var \Pay_com_payments */
    private $module;

    public function __construct(\Pay_com_payments $module)
    {
        $this->module = $module;
    }

    public function module(): \Pay_com_payments
    {
        return $this->module;
    }

    public function settings(): Settings
    {
        return $this->make('settings', function (): Settings {
            $store = new PsConfigStore();
            $deployment = new Deployment();

            return new Settings($store, new Credentials($store, $this->encryptor(), $deployment), $deployment);
        });
    }

    public function credentials(): Credentials
    {
        return $this->settings()->credentials();
    }

    public function encryptor(): PsEncryptor
    {
        return $this->make('encryptor', static function (): PsEncryptor {
            return new PsEncryptor();
        });
    }

    public function logger(): Logger
    {
        return $this->make('logger', function (): Logger {
            $dir = \defined('_PS_ROOT_DIR_') ? _PS_ROOT_DIR_ . '/var/logs' : sys_get_temp_dir();
            $shop = \Context::getContext()->shop;
            $debug = $this->settings()->debug($shop instanceof \Shop && $shop->id ? Scope::ofShop((int) $shop->id) : Scope::all());

            return new RedactingLogger(new FileLogger($dir, $debug));
        });
    }

    public function lock(): Lock
    {
        return $this->make('lock', static function (): Lock {
            return new MysqlLock();
        });
    }

    public function clients(): ClientFactory
    {
        return $this->make('clients', function (): ClientFactory {
            return new ClientFactory(new Transport(), $this->settings());
        });
    }

    public function states(): OrderStates
    {
        return $this->make('states', static function (): OrderStates {
            return new OrderStates();
        });
    }

    public function links(): DbLinkRepository
    {
        return $this->make('links', static function (): DbLinkRepository {
            return new DbLinkRepository();
        });
    }

    public function backend(): PsOrderBackend
    {
        return $this->make('backend', static function (): PsOrderBackend {
            return new PsOrderBackend();
        });
    }

    public function heldMail(): HeldMail
    {
        return $this->make('held_mail', static function (): HeldMail {
            return new HeldMail();
        });
    }

    public function restores(): DbCartRestores
    {
        return $this->make('restores', static function (): DbCartRestores {
            return new DbCartRestores();
        });
    }

    public function gateway(): PsOrderGateway
    {
        return $this->make('gateway', function (): PsOrderGateway {
            return new PsOrderGateway($this->backend(), $this->links(), $this->states(), $this->heldMail(), $this->restores(), $this->payments(), $this->logger(), $this->savedCards());
        });
    }

    public function payments(): PaymentReader
    {
        return $this->make('payments', function (): PaymentReader {
            return new PaymentReader($this->clients(), $this->logger());
        });
    }

    public function settlement(): Settlement
    {
        return $this->make('settlement', function (): Settlement {
            return new Settlement($this->clients(), $this->gateway(), $this->backend(), $this->links(), $this->lock(), $this->logger());
        });
    }

    public function blocker(): SessionBlocker
    {
        return $this->make('blocker', function (): SessionBlocker {
            return new SessionBlocker($this->clients(), $this->logger());
        });
    }

    public function customerReference(): CustomerReference
    {
        return $this->make('customer_reference', static function (): CustomerReference {
            return new CustomerReference();
        });
    }

    public function sessionLimit(): SessionLimit
    {
        return $this->make('session_limit', static function (): SessionLimit {
            return new SessionLimit();
        });
    }

    public function sessions(): SessionService
    {
        return $this->make('sessions', function (): SessionService {
            return new SessionService(
                new DbSessionStore($this->encryptor()),
                $this->clients(),
                $this->settings(),
                $this->links(),
                $this->backend(),
                new PsOrderFields(),
                $this->sessionLimit()
            );
        });
    }

    public function attacher(): Attacher
    {
        return $this->make('attacher', function (): Attacher {
            return new Attacher(
                $this->sessions(),
                $this->links(),
                $this->settlement(),
                $this->blocker(),
                $this->backend(),
                $this->states(),
                $this->restores(),
                [$this, 'confirmationUrl'],
                $this->logger(),
                $this->savedCards()
            );
        });
    }

    public function placement(): Placement
    {
        return $this->make('placement', function (): Placement {
            return new Placement($this->module, $this->attacher(), $this->backend(), $this->states(), $this->customerReference(), $this->logger());
        });
    }

    public function cartRestorer(): CartRestorer
    {
        return $this->make('cart_restorer', function (): CartRestorer {
            return new CartRestorer($this->links(), $this->restores(), $this->states(), $this->settlement());
        });
    }

    public function returns(): ReturnHandler
    {
        return $this->make('returns', function (): ReturnHandler {
            return new ReturnHandler($this->links(), $this->settlement(), $this->logger());
        });
    }

    public function express(): Express\ExpressCheckout
    {
        return $this->make('express', function (): Express\ExpressCheckout {
            return new Express\ExpressCheckout($this->module, $this->sessions(), $this->placement(), $this->expressAvailability(), new Express\Payer(), $this->logger());
        });
    }

    public function expressAvailability(): Express\Availability
    {
        return $this->make('express_availability', function (): Express\Availability {
            return new Express\Availability($this->settings());
        });
    }

    public function savedCards(): Cards\SavedCards
    {
        return $this->make('saved_cards', function (): Cards\SavedCards {
            return new Cards\SavedCards(new Cards\DbCardStore(), $this->settings(), $this->customerReference(), $this->clients(), $this->logger());
        });
    }

    public function setupSessions(): Cards\SetupSessions
    {
        return $this->make('setup_sessions', function (): Cards\SetupSessions {
            return new Cards\SetupSessions(new DbSessionStore($this->encryptor()), $this->clients(), $this->settings(), $this->customerReference(), $this->savedCards(), $this->sessionLimit());
        });
    }

    public function connect(): Connect\ConnectService
    {
        return $this->make('connect', function (): Connect\ConnectService {
            return new Connect\ConnectService(
                $this->clients(),
                $this->settings(),
                new Connect\PendingConnectStore(new PsConfigStore(), $this->encryptor()),
                new Connect\PsShopUrls(static function (): string {
                    $router = \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance()->get('router');

                    $url = (string) $router->generate('pay_com_payments_connect_return', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);

                    // PrestaShop's router answers with a path: the back office's own address goes first.
                    return strpos($url, '/') === 0 ? \Tools::getShopDomainSsl(true) . $url : $url;
                }),
                $this->logger(),
                $this->accountMethods()
            );
        });
    }

    /** The payment methods of the merchant's Pay.com account, per key. */
    public function accountMethods(): Checkout\AccountMethods
    {
        return $this->make('account_methods', function (): Checkout\AccountMethods {
            return new Checkout\AccountMethods(new PsConfigStore(), $this->settings(), $this->clients(), $this->logger());
        });
    }

    /** Why a shop has no key for its environment, in the employee's language: connect, or enter the key. */
    public function noKeyMessages(): Config\NoKeyMessages
    {
        return $this->make('no_key_messages', function (): Config\NoKeyMessages {
            return new Config\NoKeyMessages($this->module, $this->settings()->deployment()->connectAvailable());
        });
    }

    public function refunds(): Order\DbRefunds
    {
        return $this->make('refunds', static function (): Order\DbRefunds {
            return new Order\DbRefunds();
        });
    }

    public function refundNotes(): Webhook\RefundNotes
    {
        return $this->make('refund_notes', function (): Webhook\RefundNotes {
            return new Webhook\RefundNotes($this->links(), $this->backend(), $this->refunds(), $this->logger());
        });
    }

    public function slipRefunds(): Order\SlipRefunds
    {
        return $this->make('slip_refunds', function (): Order\SlipRefunds {
            return new Order\SlipRefunds($this->clients(), $this->links(), $this->backend(), $this->refunds(), $this->payments(), $this->refundNotes(), $this->logger());
        });
    }

    public function queue(): Webhook\DbEventQueue
    {
        return $this->make('queue', static function (): Webhook\DbEventQueue {
            return new Webhook\DbEventQueue();
        });
    }

    public function webhooks(): Webhook\WebhookHandler
    {
        return $this->make('webhooks', function (): Webhook\WebhookHandler {
            return new Webhook\WebhookHandler(
                $this->settings(),
                $this->links(),
                $this->settlement(),
                $this->queue(),
                $this->refundNotes(),
                $this->logger()
            );
        });
    }

    public function reconciler(): Cron\Reconciler
    {
        return $this->make('reconciler', function (): Cron\Reconciler {
            return new Cron\Reconciler($this->links(), $this->settlement(), $this->blocker(), $this->backend(), $this->states(), $this->logger());
        });
    }

    public function cron(): Cron\Cron
    {
        return $this->make('cron', function (): Cron\Cron {
            return new Cron\Cron($this->queue(), $this->webhooks(), $this->reconciler(), $this->lock(), $this->encryptor(), $this->logger(), $this->accountMethods(), $this->slipRefunds());
        });
    }

    public function orderActions(): Order\OrderActions
    {
        return $this->make('order_actions', function (): Order\OrderActions {
            return new Order\OrderActions($this->clients(), $this->settlement(), $this->links(), $this->backend(), $this->states(), $this->refunds(), $this->slipRefunds(), $this->logger());
        });
    }

    public function orderEvents(): Order\OrderEvents
    {
        return $this->make('order_events', function (): Order\OrderEvents {
            return new Order\OrderEvents($this->settings(), $this->links(), $this->orderActions(), $this->slipRefunds(), $this->blocker(), $this->settlement(), $this->backend(), $this->states(), $this->logger());
        });
    }

    /** The shop's own address (Apple Pay's domain). */
    public function shopUrls(): Connect\PsShopUrls
    {
        return $this->make('shop_urls', static function (): Connect\PsShopUrls {
            return new Connect\PsShopUrls(static function (): string {
                return '';
            });
        });
    }

    public function applePayRegistration(): ApplePay\DomainRegistration
    {
        return $this->make('apple_pay_registration', function (): ApplePay\DomainRegistration {
            return new ApplePay\DomainRegistration($this->clients(), $this->credentials(), $this->shopUrls(), $this->logger(), null, null, null, $this->noKeyMessages());
        });
    }

    public function applePayAssociation(): ApplePay\DomainAssociation
    {
        return $this->make('apple_pay_association', function (): ApplePay\DomainAssociation {
            return new ApplePay\DomainAssociation($this->settings(), new Transport(), $this->logger());
        });
    }

    /** PrestaShop's order confirmation page for an order. */
    public function confirmationUrl(Order\OrderView $order): string
    {
        return \Context::getContext()->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $order->cartId,
            'id_module' => (int) $this->module->id,
            'id_order' => $order->id,
            'key' => $order->secureKey,
        ]);
    }

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private function make(string $name, callable $factory)
    {
        if (!isset($this->made[$name])) {
            $this->made[$name] = $factory();
        }

        return $this->made[$name];
    }
}
