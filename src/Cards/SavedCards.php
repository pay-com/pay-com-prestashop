<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cards;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Model\PaymentSession;
use PayCom\PrestaShop\Vendor\Commerce\Model\SavedPaymentMethod;
use PayCom\PrestaShop\Vendor\Commerce\Model\SetupSession;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Checkout\CustomerReference;
use PayCom\PrestaShop\Checkout\SavedSource;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\CardKeeper;
use PayCom\PrestaShop\Order\OrderView;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\NotConfigured;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Registered customers' saved cards (pay_com_card): kept only from what Pay.com's API says a paid
 * session or a setup session saved for the customer's own reference, never from the browser; paid
 * with on the order's session (the browser gets the pm_… in a JSON body only after the server
 * checked it); listed, deleted and synced in My account. Each card records the stack and
 * environment it was saved in, and only shows there.
 */
class SavedCards implements CardKeeper, SavedSource
{
    private const SYNC_EVERY = 600;

    /** @var CardStore */
    private $store;

    /** @var Settings */
    private $settings;

    /** @var CustomerReference */
    private $references;

    /** @var ClientFactory */
    private $clients;

    /** @var Logger */
    private $logger;

    /** @var callable(int): bool whether a customer is registered (not a guest) */
    private $registered;

    public function __construct(CardStore $store, Settings $settings, CustomerReference $references, ClientFactory $clients, Logger $logger, ?callable $registered = null)
    {
        $this->store = $store;
        $this->settings = $settings;
        $this->references = $references;
        $this->clients = $clients;
        $this->logger = $logger;
        $this->registered = $registered ?? static function (int $customerId): bool {
            $customer = new \Customer($customerId);

            return \Validate::isLoadedObject($customer) && !$customer->is_guest;
        };
    }

    /** A paid, authorized or funds-pending order's session saved its card: keep it. */
    public function keepFromSession(OrderView $order, PaymentSession $session, string $environment): void
    {
        $this->keep($order->customerId, Scope::shop($order->shopId, $order->shopGroupId), $session->customerReferenceId, $session->savedPaymentMethod(), $environment);
    }

    /** A setup session the customer was given saved a card (Add a card). */
    public function keepFromSetup(int $customerId, Scope $scope, SetupSession $session, string $environment): bool
    {
        return $this->keep($customerId, $scope, $session->customerReferenceId, $session->savedPaymentMethod(), $environment);
    }

    public function sourceFor(string $publicId, OrderView $order): ?string
    {
        if ($order->guest || !preg_match('/^[0-9a-f]{32}$/', $publicId)) {
            return null;
        }
        $card = $this->store->byPublicId($publicId);
        $environment = $this->settings->environmentKey(Scope::shop($order->shopId, $order->shopGroupId));
        if ($card === null || !$card['active'] || $card['customer_id'] !== $order->customerId || $card['environment'] !== $environment) {
            return null;
        }

        return $card['payment_method_id'];
    }

    /**
     * The customer's cards for the checkout and My account: never the pm_….
     *
     * @return array<int, array{public_id: string, brand: string, last4: string, exp: string}>
     */
    public function shown(int $customerId, Scope $scope): array
    {
        if ($customerId <= 0 || !$this->settings->flag('PAY_COM_SAVED_CARDS', $scope)) {
            return [];
        }
        $cards = [];
        foreach ($this->store->forCustomer($customerId, $this->settings->environmentKey($scope)) as $card) {
            $cards[] = [
                'public_id' => $card['public_id'],
                'brand' => ucfirst($card['brand']),
                'last4' => $card['last4'],
                'exp' => sprintf('%02d/%04d', $card['exp_month'], $card['exp_year']),
            ];
        }

        return $cards;
    }

    /**
     * The payment step's list: a signed-in customer's cards.
     *
     * @return array<int, array{public_id: string, brand: string, last4: string, exp: string}>
     */
    public function forCheckout(\Context $context): array
    {
        $customer = $context->customer;
        if (!$customer instanceof \Customer || !$customer->isLogged() || $customer->is_guest) {
            return [];
        }
        $shop = $context->shop;

        return $this->shown((int) $customer->id, Scope::shop((int) $shop->id, (int) $shop->id_shop_group));
    }

    /**
     * Deletes the card here and at Pay.com, with the key of the environment it was saved in. A
     * refusal at Pay.com still deletes it here (logged without the pm_…).
     */
    public function delete(string $publicId, int $customerId, Scope $scope): bool
    {
        $card = $this->store->byPublicId($publicId);
        if ($card === null || $card['customer_id'] !== $customerId || !$card['active']) {
            return false;
        }
        $this->store->deactivate($card['id']);
        try {
            $this->clients->forEnvironment($card['environment'], $scope)->deletePaymentMethod($card['payment_method_id'], 'delete-' . $card['public_id']);
        } catch (ApiException|TransportException|NotConfigured $e) {
            $this->logger->warning('Could not delete a saved card at Pay.com', [
                'customer_id' => $customerId,
                'error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : \get_class($e),
            ]);
        }

        return true;
    }

    /**
     * Before My account shows the cards: drops the ones Pay.com no longer has (deleted in its
     * dashboard, say), at most every ten minutes per customer. All are kept when the list is empty
     * or can't be read.
     */
    public function sync(int $customerId, Scope $scope): void
    {
        $environment = $this->settings->environmentKey($scope);
        $cards = $this->store->forCustomer($customerId, $environment);
        if ($cards === [] || !$this->store->syncDue($customerId, $environment, self::SYNC_EVERY)) {
            return;
        }
        try {
            $listed = $this->clients->forScope($scope)->listCustomerPaymentMethods($this->references->forCustomer($customerId));
        } catch (ApiException|TransportException|NotConfigured $e) {
            return;
        }
        $this->store->synced($customerId, $environment);
        if ($listed === []) {
            return;
        }
        $known = array_map(static function (array $method): string {
            return (string) ($method['id'] ?? '');
        }, $listed);
        foreach ($cards as $card) {
            if (!\in_array($card['payment_method_id'], $known, true)) {
                $this->store->deactivate($card['id']);
            }
        }
    }

    private function keep(int $customerId, Scope $scope, ?string $sessionReference, ?SavedPaymentMethod $method, string $environment): bool
    {
        if ($method === null || $customerId <= 0 || !$this->settings->flag('PAY_COM_SAVED_CARDS', $scope)
            || !($this->registered)($customerId) || !$method->isCard() || $method->isWallet()
        ) {
            return false;
        }
        $reference = $this->references->forCustomer($customerId);
        if ($sessionReference === null || !hash_equals($reference, $sessionReference)) {
            return false;
        }
        $this->store->add([
            'customer_id' => $customerId,
            'shop_id' => (int) $scope->shopId,
            'customer_reference' => $reference,
            'payment_method_id' => $method->id,
            'public_id' => bin2hex(random_bytes(16)),
            'brand' => strtolower((string) $method->brand),
            'last4' => (string) $method->last4,
            'exp_month' => (int) $method->expMonth,
            'exp_year' => (int) $method->expYear,
            'environment' => $environment !== '' ? $environment : $this->settings->environmentKey($scope),
        ]);

        return true;
    }
}
