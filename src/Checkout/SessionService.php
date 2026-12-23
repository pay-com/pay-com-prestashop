<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\OrderBackend;
use PayCom\PrestaShop\Order\OrderView;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\PsOrderGateway;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Payment sessions for carts and orders. A cart keeps one session while its shopper, shop,
 * currency and save mode stay the same and it isn't about to expire; a new total is PATCHed. When the
 * order exists, the session is PATCHed to it (tieToOrder): its exact total, the reference,
 * metadata.order_id, billing and shipping.
 */
class SessionService
{
    /** @var SessionStore */
    private $store;

    /** @var ClientFactory */
    private $clients;

    /** @var Settings */
    private $settings;

    /** @var LinkRepository */
    private $links;

    /** @var OrderBackend */
    private $orders;

    /** @var OrderFields */
    private $fields;

    /** @var SessionLimit */
    private $limit;

    public function __construct(
        SessionStore $store,
        ClientFactory $clients,
        Settings $settings,
        LinkRepository $links,
        OrderBackend $orders,
        OrderFields $fields,
        SessionLimit $limit,
    ) {
        $this->store = $store;
        $this->clients = $clients;
        $this->settings = $settings;
        $this->links = $links;
        $this->orders = $orders;
        $this->fields = $fields;
        $this->limit = $limit;
    }

    /**
     * The cart's session, reused while it can be, otherwise a new one.
     *
     * @return array{session_id: string, client_secret: string, total: string, currency: string, save_card: string}
     */
    public function forCart(CartContext $cart, string $slot = SessionStore::SLOT_CART, ?string $owner = null): array
    {
        $owner = $owner ?? (string) $cart->cartId;
        $saveMode = $this->saveMode($slot, $cart->scope, $cart->registered);
        $environment = $this->settings->environmentKey($cart->scope);
        $stored = $this->store->get($slot, $owner);
        $same = $stored !== null
            && $stored->cartId === $cart->cartId
            && $stored->shopId === $cart->shopId()
            && $stored->customerReference === $cart->customerReference
            && $stored->currency === $cart->currency
            && $stored->saveCard === $saveMode
            && $stored->environment === $environment
            && SessionLifetime::isFresh($stored->createdAt);
        if ($same && $stored !== null) {
            if ($stored->amount === $cart->amount) {
                return self::shown($stored);
            }
            try {
                $this->clients->forScope($cart->scope)->updatePaymentSession($stored->sessionId, [
                    'amount' => $cart->amount,
                    'currency' => $cart->currency,
                ]);
                $stored->amount = $cart->amount;
                $this->store->put($slot, $owner, $stored);

                return self::shown($stored);
            } catch (ApiException $e) {
                // Processed, expired or paying: a new one, unless a payment on it may still go through.
                if ($this->release($stored, $cart->scope) === SessionRelease::IN_PROGRESS) {
                    throw new OrderCannotBePaid(OrderCannotBePaid::IN_PROGRESS);
                }
                $this->store->forget($slot, $owner);
            }
        }
        $created = $this->create($cart->scope, $cart->amount, $cart->currency, $cart->customerReference, $saveMode, [], $cart->cartId);
        $this->store->put($slot, $owner, $created);

        return self::shown($created);
    }

    public function stored(string $slot, string $owner): ?StoredSession
    {
        return $this->store->get($slot, $owner);
    }

    public function forget(string $slot, string $owner): void
    {
        $this->store->forget($slot, $owner);
    }

    public function forgetSession(string $sessionId): void
    {
        $this->store->forgetSession($sessionId);
    }

    /** Whether the page's session can still take the order: this shop's, where it takes payments now, not about to expire. */
    public function usable(StoredSession $stored, OrderView $order): bool
    {
        return $stored->shopId === $order->shopId
            && $stored->environment === $this->settings->environmentKey(self::scope($order))
            && SessionLifetime::isFresh($stored->createdAt);
    }

    /**
     * Makes sure nobody can pay a session any more.
     *
     * @return string SessionRelease::RELEASED, IN_PROGRESS or COMPLETED
     *
     * @throws OrderCannotBePaid when Pay.com doesn't say
     */
    public function release(StoredSession $stored, Scope $scope): string
    {
        try {
            return $this->clients->forEnvironment($stored->environment, $scope)->releasePaymentSession($stored->sessionId);
        } catch (ApiException|TransportException $e) {
            throw new OrderCannotBePaid(OrderCannotBePaid::NO_ANSWER);
        }
    }

    /**
     * The order's row, kept before it has a session: an order whose session can't be made is still
     * found, and cancelled, by the reconciler.
     */
    public function linkOrder(OrderView $order, string $customerReference): PaymentLink
    {
        $link = $this->links->forOrder($order->id);
        $link->cartId = $order->cartId;
        $link->shopId = $order->shopId;
        $link->customerId = $order->customerId;
        $link->orderReference = $order->reference;
        $link->reference = $this->reference($order);
        $link->customerReference = $customerReference;
        $this->links->save($link);

        return $link;
    }

    /**
     * PATCHes the shown session to the order and links them.
     *
     * @throws ApiException when Pay.com refuses (a payment in flight, processed, expired)
     * @throws TransportException when it doesn't answer
     */
    public function tieToOrder(OrderView $order, StoredSession $stored, string $slot, string $owner): void
    {
        $fields = $this->orderFields($order);
        $this->clients->forScope(self::scope($order))->updatePaymentSession($stored->sessionId, $fields);
        $this->link($order, $stored);
        $stored->amount = (int) $fields['amount'];
        $stored->currency = (string) $fields['currency'];
        $this->store->put($slot, $owner, $stored);
    }

    /**
     * A new session made for the order itself (the shown one couldn't take it).
     *
     * @return array{session_id: string, client_secret: string, total: string, currency: string, save_card: string}
     */
    public function createForOrder(OrderView $order, string $slot, string $owner, string $customerReference, bool $registered): array
    {
        $fields = $this->orderFields($order);
        $scope = self::scope($order);
        $extra = $fields;
        unset($extra['amount'], $extra['currency']);
        $created = $this->create(
            $scope,
            (int) $fields['amount'],
            (string) $fields['currency'],
            $customerReference,
            $this->saveMode($slot, $scope, $registered),
            $extra,
            $order->cartId
        );
        $this->link($order, $created);
        $this->store->put($slot, $owner, $created);

        return self::shown($created);
    }

    public function returnUrl(string $token, int $shopId): string
    {
        return $this->fields->returnUrl($token, $shopId);
    }

    /**
     * @return array<string, mixed>
     */
    public function orderFields(OrderView $order): array
    {
        $group = $this->orders->group($order);
        $number = $order->reference;

        return array_merge([
            'amount' => PsOrderGateway::amount($group),
            'currency' => $order->currency,
            'reference' => $this->reference($order),
            'description' => sprintf('Order %s', $number),
            'metadata' => [
                'order_id' => (string) $order->id,
                'order_reference' => $number,
                'source' => 'prestashop',
                'site' => $this->fields->siteUrl($order->shopId),
                'plugin_version' => Settings::MODULE_VERSION,
            ],
        ], $this->fields->customerDetails($order));
    }

    /**
     * The reference the order's payments carry, kept from its first session: with a prefix changed
     * since, a payment on an earlier session would look like another order's.
     */
    private function reference(OrderView $order): string
    {
        $kept = $this->links->forOrder($order->id)->reference;

        return $kept !== '' ? $kept : $this->settings->referencePrefix(self::scope($order)) . $order->reference;
    }

    public function saveMode(string $slot, Scope $scope, bool $registered): string
    {
        // A product page's express purchase never saves a card: the wallet pays.
        return $slot === SessionStore::SLOT_EXPRESS ? Settings::SAVE_OFF : $this->settings->saveMode($scope, $registered);
    }

    public static function scope(OrderView $order): Scope
    {
        return Scope::shop($order->shopId, $order->shopGroupId);
    }

    /**
     * @return array{session_id: string, client_secret: string, total: string, currency: string, save_card: string}
     */
    public static function shown(StoredSession $session): array
    {
        return [
            'session_id' => $session->sessionId,
            'client_secret' => $session->clientSecret,
            'total' => Money::fromMinorUnits($session->amount, $session->currency),
            'currency' => $session->currency,
            'save_card' => $session->saveCard,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function create(Scope $scope, int $amount, string $currency, string $customerReference, string $saveMode, array $extra, int $cartId): StoredSession
    {
        $this->limit->hit($customerReference);
        $token = bin2hex(random_bytes(20));
        $params = array_merge([
            'amount' => $amount,
            'currency' => $currency,
            'exponent' => Money::exponent($currency),
            'customer_reference_id' => $customerReference,
            'capture' => $this->settings->captureAutomatically($scope),
            'return_url' => $this->fields->returnUrl($token, (int) $scope->shopId),
            'metadata' => ['source' => 'prestashop'],
        ], $extra);
        // No setup_future_usage: it would save every card, also of a shopper who left the form's "save
        // card" box unticked. A ticked one is saved without it.
        $createdAt = time();
        $session = $this->clients->forScope($scope)->createPaymentSession($params, 'pay-com-' . bin2hex(random_bytes(16)));
        if ($session->clientSecret === null || $session->clientSecret === '') {
            throw new \RuntimeException('Pay.com did not return a client secret.');
        }

        return new StoredSession(
            $session->id,
            $session->clientSecret,
            $token,
            (int) $scope->shopId,
            $cartId,
            $amount,
            $currency,
            $customerReference,
            $saveMode,
            $this->settings->environmentKey($scope),
            $createdAt
        );
    }

    private function link(OrderView $order, StoredSession $session): void
    {
        $link = $this->linkOrder($order, $session->customerReference);
        $link->sessionId = $session->sessionId;
        $link->returnTokenHash = hash('sha256', $session->returnToken);
        $link->environment = $session->environment;
        $link->inProgressSince = null;
        $this->links->save($link);
    }
}
