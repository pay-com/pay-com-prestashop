<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cards;

use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\PrestaShop\Checkout\CustomerReference;
use PayCom\PrestaShop\Checkout\SessionLimit;
use PayCom\PrestaShop\Checkout\SessionStore;
use PayCom\PrestaShop\Checkout\StoredSession;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Add a card in My account: one setup session per customer, shop and environment, for their own
 * reference (off_session, cards only), reused until a card is saved on it or it is about to expire.
 * The card is kept only for the setup session that customer was given, from what
 * GET /sessions/setup/:id says it saved.
 */
class SetupSessions
{
    public const SLOT = 'setup';

    /** @var SessionStore */
    private $store;

    /** @var ClientFactory */
    private $clients;

    /** @var Settings */
    private $settings;

    /** @var CustomerReference */
    private $references;

    /** @var SavedCards */
    private $cards;

    /** @var SessionLimit */
    private $limit;

    public function __construct(SessionStore $store, ClientFactory $clients, Settings $settings, CustomerReference $references, SavedCards $cards, SessionLimit $limit)
    {
        $this->store = $store;
        $this->clients = $clients;
        $this->settings = $settings;
        $this->references = $references;
        $this->cards = $cards;
        $this->limit = $limit;
    }

    /**
     * @return array{sessionId: string, clientSecret: string}
     */
    public function forCustomer(int $customerId, Scope $scope): array
    {
        $owner = self::owner($customerId, $scope);
        $environment = $this->settings->environmentKey($scope);
        $stored = $this->store->get(self::SLOT, $owner);
        if ($stored !== null && $stored->environment === $environment && SessionLifetime::isFresh($stored->createdAt)) {
            return ['sessionId' => $stored->sessionId, 'clientSecret' => $stored->clientSecret];
        }
        $reference = $this->references->forCustomer($customerId);
        $this->limit->hit($reference);
        $createdAt = time();
        $session = $this->clients->forScope($scope)->createSetupSession([
            'customer_reference_id' => $reference,
            'setup_future_usage' => 'off_session',
            'payment_method_types' => ['card'],
            'metadata' => ['source' => 'prestashop'],
        ], 'pay-com-' . bin2hex(random_bytes(16)));
        if ($session->clientSecret === null || $session->clientSecret === '') {
            throw new \RuntimeException('Pay.com did not return a client secret.');
        }
        $this->store->put(self::SLOT, $owner, new StoredSession(
            $session->id,
            $session->clientSecret,
            bin2hex(random_bytes(20)),
            (int) $scope->shopId,
            0,
            0,
            '',
            $reference,
            Settings::SAVE_OPTIONAL,
            $environment,
            $createdAt
        ));

        return ['sessionId' => $session->id, 'clientSecret' => $session->clientSecret];
    }

    /** Keeps the card the customer's own setup session saved; false when nothing (of theirs) was. */
    public function save(int $customerId, Scope $scope, string $sessionId): bool
    {
        $owner = self::owner($customerId, $scope);
        $stored = $this->store->get(self::SLOT, $owner);
        if ($stored === null || $sessionId === '' || !hash_equals($stored->sessionId, $sessionId)) {
            return false;
        }
        $session = $this->clients->forEnvironment($stored->environment, $scope)->getSetupSession($stored->sessionId);
        if (!$this->cards->keepFromSetup($customerId, $scope, $session, $stored->environment)) {
            return false;
        }
        $this->store->forget(self::SLOT, $owner);

        return true;
    }

    private static function owner(int $customerId, Scope $scope): string
    {
        return 'customer:' . $customerId . ':' . $scope->key();
    }
}
