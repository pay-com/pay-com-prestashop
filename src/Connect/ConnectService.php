<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Connect;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Connect\ConnectException;
use PayCom\PrestaShop\Vendor\Commerce\Connect\ConnectRequest;
use PayCom\PrestaShop\Vendor\Commerce\Connect\PendingConnect;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Webhook\Event;
use PayCom\PrestaShop\Checkout\AccountMethods;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Connect with Pay.com (commerce-core's ConnectClient) for both environments,
 * the webhook endpoint it creates, Connect again and Disconnect, and keys typed by hand. A new key
 * reads the account's payment methods (AccountMethods); Disconnect drops them.
 *
 * A copy of another shop's database (a clone, a staging shop) holds that shop's keys and endpoints:
 * each records the host and path it was set up on, and on another address they are only removed
 * from the copy, never revoked or deleted at Pay.com.
 */
class ConnectService
{
    private const PENDING_TTL = 900;

    /** @var ClientFactory */
    private $clients;

    /** @var Credentials */
    private $credentials;

    /** @var Settings */
    private $settings;

    /** @var PendingConnectStore */
    private $pending;

    /** @var ShopUrls */
    private $urls;

    /** @var Logger */
    private $logger;

    /** @var AccountMethods */
    private $methods;

    public function __construct(ClientFactory $clients, Settings $settings, PendingConnectStore $pending, ShopUrls $urls, Logger $logger, AccountMethods $methods)
    {
        $this->clients = $clients;
        $this->settings = $settings;
        $this->credentials = $settings->credentials();
        $this->pending = $pending;
        $this->urls = $urls;
        $this->logger = $logger;
        $this->methods = $methods;
    }

    /**
     * @return string the sign-in URL to send the employee to
     *
     * @throws ConnectException with a message for the employee
     */
    public function start(Scope $scope, int $employeeId): string
    {
        if (!$this->settings->deployment()->connectAvailable()) {
            throw new ConnectException('unavailable', 'Connecting with Pay.com is not available yet. Enter your API keys instead.');
        }
        try {
            $request = new ConnectRequest('prestashop', $this->urls->siteUrl($scope), $this->urls->connectReturnUrl(), Environment::ALL, Settings::MODULE_VERSION);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Connect needs the back office on the shop\'s address', [
                'site' => $this->urls->siteUrl($scope),
                'return' => strtok($this->urls->connectReturnUrl(), '?'),
            ]);
            throw new ConnectException('site_mismatch', sprintf('Connecting needs the back office on the same address as the shop (%s). Enter an API key instead.', $this->urls->siteUrl($scope)));
        }
        try {
            $pending = $this->clients->connect()->start($request);
        } catch (ConnectException $e) {
            $this->logger->error('Could not start connecting to Pay.com', ['reason' => $e->reason()]);
            throw $e;
        }
        $this->pending->put($employeeId, array_merge($pending->toStorage(), [
            'employee_id' => $employeeId,
            'stack' => $this->settings->deployment()->stack()->name(),
            'shop_id' => $scope->shopId,
            'shop_group_id' => $scope->shopGroupId,
            'expires_at' => time() + self::PENDING_TTL,
        ]));

        return $pending->authorizeUrl;
    }

    /**
     * @param array<string, string> $returned the return URL's query (code, state, iss, error)
     *
     * @return array{type: string, message: string}
     */
    public function finish(array $returned, int $employeeId): array
    {
        // Single use, whatever happens next.
        $stored = $this->pending->take($employeeId);
        if (!\is_array($stored) || (int) ($stored['employee_id'] ?? 0) !== $employeeId
            || (int) ($stored['expires_at'] ?? 0) < time()
            || !hash_equals((string) ($stored['state'] ?? ''), (string) ($returned['state'] ?? ''))
        ) {
            return self::notice('error', 'This connect link has expired or was started by someone else. Please connect again.');
        }
        if (($stored['stack'] ?? '') !== $this->settings->deployment()->stack()->name()) {
            return self::notice('error', 'The module\'s mode changed while connecting. Please connect again.');
        }
        $scope = isset($stored['shop_id'])
            ? Scope::shop((int) $stored['shop_id'], (int) ($stored['shop_group_id'] ?? 0))
            : Scope::all();
        try {
            $connections = $this->clients->connect()->complete(PendingConnect::fromStorage($stored), $returned);
        } catch (ConnectException $e) {
            $this->logger->warning('Connecting to Pay.com did not finish', ['reason' => $e->reason()]);

            return self::notice($e->reason() === 'access_denied' ? 'warning' : 'error', $e->getMessage());
        }
        $site = $this->urls->siteKey($scope);
        $url = $this->urls->webhookUrl($scope);
        $previousKeys = [];
        $previousEndpoints = [];
        $leftElsewhere = [];
        foreach (array_keys($connections) as $environment) {
            $connected = $this->credentials->keySource($environment, $scope) !== ''
                && $this->credentials->ownedBy($environment, Credentials::API_KEY, $scope);
            $previousKeys[$environment] = $connected && $this->credentials->keyConnectedHere($environment, $scope, $site)
                && $this->credentials->keySource($environment, $scope) === Credentials::SOURCE_CONNECT
                ? $this->credentials->get($environment, Credentials::API_KEY, $scope)
                : '';
            if ($connected && !$this->credentials->keyConnectedHere($environment, $scope, $site)) {
                $leftElsewhere[] = self::label($environment);
            }
            $previousEndpoints[$environment] = $this->credentials->webhookEndpointHere($environment, $scope, $url)
                ? $this->credentials->webhookEndpoint($environment, $scope)
                : '';
        }
        foreach ($connections as $environment => $connection) {
            $this->credentials->saveConnection($environment, $connection, $scope, $site);
        }
        $connected = [];
        $withoutWebhook = [];
        foreach ($connections as $environment => $connection) {
            $webhook = $this->createWebhook($environment, (string) $connection->apiKey, $scope);
            if ($webhook === false) {
                $withoutWebhook[] = self::label($environment);
            }
            // The workspace's payment methods, as options of the checkout. A failure keeps the last
            // list; the daily refresh and the page's Refresh button try again.
            $this->methods->refresh($scope, $environment);
            // The endpoint this one replaces belongs to the old key's account: delete it with that key.
            if ($webhook === true && $previousEndpoints[$environment] !== '') {
                $this->deleteWebhookQuietly($environment, $previousKeys[$environment], $previousEndpoints[$environment]);
            }
            // Connecting again replaces the old key: revoke it, so only one works.
            if ($previousKeys[$environment] !== '' && $previousKeys[$environment] !== $connection->apiKey) {
                $this->revokeQuietly($previousKeys[$environment]);
            }
            $this->logger->info('Connected to Pay.com', [
                'stack' => $this->settings->deployment()->stack()->name(),
                'environment' => $environment,
                'scope' => $scope->key(),
                'connection_id' => $connection->id,
                'merchant_id' => $connection->merchantId,
            ]);
            $connected[] = sprintf('%s: %s', self::label($environment), $connection->merchantName);
        }
        $message = sprintf('Connected to Pay.com. %s.', implode('. ', $connected));
        if ($leftElsewhere !== []) {
            $message .= ' ' . sprintf(
                'The keys this shop had (%s) were set up on another shop address, so they were left working there. Revoke them in the Pay.com dashboard if they are no longer used.',
                implode(', ', $leftElsewhere)
            );
        }
        if ($withoutWebhook !== []) {
            $message .= ' ' . sprintf(
                'Webhooks for %s could not be set up automatically (the shop needs HTTPS). In the Pay.com dashboard, send events to %s and enter the signing secret below.',
                implode(', ', $withoutWebhook),
                $url
            );
        }

        return self::notice($withoutWebhook === [] && $leftElsewhere === [] ? 'success' : 'warning', $message);
    }

    /**
     * @return array{type: string, message: string}
     */
    public function disconnect(string $environment, Scope $scope): array
    {
        if (!Environment::isValid($environment)) {
            return self::notice('error', 'Unknown Pay.com environment.');
        }
        if (!$this->credentials->ownedBy($environment, Credentials::API_KEY, $scope) && $this->credentials->webhookEndpoint($environment, $scope) === '') {
            return self::notice('warning', 'This shop uses the key set for all shops: disconnect it there.');
        }
        $source = $this->credentials->keySource($environment, $scope);
        $key = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        $here = $this->credentials->keyConnectedHere($environment, $scope, $this->urls->siteKey($scope));
        // The shop's webhook endpoint goes with its key: delete it while the key still works.
        $endpoint = $this->credentials->webhookEndpoint($environment, $scope);
        if ($endpoint !== '') {
            if ($this->credentials->webhookEndpointHere($environment, $scope, $this->urls->webhookUrl($scope))) {
                $this->deleteWebhookQuietly($environment, $key, $endpoint);
            }
            $this->credentials->forgetWebhookEndpoint($environment, $scope);
        }
        $revoked = true;
        if ($source === Credentials::SOURCE_CONNECT && $key !== '' && $here) {
            $revoked = $this->revokeQuietly($key);
        }
        $this->credentials->forgetKey($environment, $scope);
        $this->methods->forget($scope, $environment);
        if ($source === Credentials::SOURCE_CONNECT && $key !== '' && !$here) {
            return self::notice('warning', sprintf(
                '%s was removed from this shop. Its key was set up on another shop address, so it still works there; revoke it in the Pay.com dashboard if it is no longer used.',
                self::label($environment)
            ));
        }
        if (!$revoked) {
            return self::notice('warning', 'The key was removed from this shop, but Pay.com could not be reached to revoke it. Revoke it in the Pay.com dashboard.');
        }

        return self::notice('success', $source === Credentials::SOURCE_CONNECT
            ? sprintf('%s disconnected. Its key no longer works.', self::label($environment))
            : 'The API key was removed from this shop. It still works until you delete it in the Pay.com dashboard.');
    }

    /**
     * A key typed in the settings: checked against the environment's API before it is kept. It
     * replaces (and, when this shop connected it, revokes) a connected key.
     *
     * @return array{type: string, message: string}
     */
    public function saveManualKey(string $environment, string $apiKey, Scope $scope): array
    {
        $apiKey = trim($apiKey);
        if (!Environment::isValid($environment) || $apiKey === '') {
            return self::notice('error', 'Enter an API key.');
        }
        try {
            $this->clients->forKey($apiKey, $environment)->paymentMethodOptions();
        } catch (ApiException $e) {
            return self::notice('error', sprintf(
                'Pay.com did not accept this key for %s (%s). Check that it is a %s key.',
                self::label($environment),
                $e->httpStatus() === 401 || $e->httpStatus() === 403 ? 'not authorized' : 'error ' . $e->httpStatus(),
                strtolower(self::label($environment))
            ));
        } catch (TransportException $e) {
            return self::notice('error', 'Pay.com could not be reached to check the key. Try again in a moment.');
        }
        $previous = $this->credentials->keySource($environment, $scope) === Credentials::SOURCE_CONNECT
            && $this->credentials->ownedBy($environment, Credentials::API_KEY, $scope)
            && $this->credentials->keyConnectedHere($environment, $scope, $this->urls->siteKey($scope))
            ? $this->credentials->get($environment, Credentials::API_KEY, $scope)
            : '';
        $this->credentials->saveManualKey($environment, $apiKey, $scope, $this->urls->siteKey($scope));
        if ($previous !== '' && $previous !== $apiKey) {
            $this->revokeQuietly($previous);
        }
        $this->methods->refresh($scope, $environment);

        return self::notice('success', sprintf('The %s API key was saved.', strtolower(self::label($environment))));
    }

    public function keyConnectedHere(string $environment, Scope $scope): bool
    {
        return $this->credentials->keyConnectedHere($environment, $scope, $this->urls->siteKey($scope));
    }

    public function webhookUrl(Scope $scope): string
    {
        return $this->urls->webhookUrl($scope);
    }

    public static function label(string $environment): string
    {
        return $environment === Environment::LIVE ? 'Live' : 'Sandbox';
    }

    /**
     * @return bool|null null when the merchant manages the endpoint (a secret typed by hand)
     */
    private function createWebhook(string $environment, string $apiKey, Scope $scope): ?bool
    {
        if ($this->credentials->get($environment, Credentials::WEBHOOK_SECRET, $scope) !== ''
            && $this->credentials->webhookEndpoint($environment, $scope) === ''
        ) {
            return null;
        }
        $url = $this->urls->webhookUrl($scope);
        if (strpos($url, 'https://') !== 0) {
            $this->logger->warning('No webhook endpoint created: the shop is not on HTTPS', ['environment' => $environment]);

            return false;
        }
        try {
            $endpoint = $this->clients->forKey($apiKey, $environment)->createWebhookEndpoint(
                $url,
                // Refunds too: one made in Pay.com's dashboard is noted on the order.
                array_merge(Event::ORDER_PAYMENT_TYPES, Event::REFUND_TYPES),
                (string) parse_url($url, PHP_URL_HOST) . ' (PrestaShop)',
                'pay-com-' . bin2hex(random_bytes(16))
            );
            $this->credentials->saveWebhookEndpoint($environment, (string) $endpoint['id'], (string) $endpoint['secret'], $scope, $url);
        } catch (ApiException|TransportException $e) {
            $this->logger->warning('Could not create the Pay.com webhook endpoint', [
                'environment' => $environment,
                'error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : \get_class($e),
            ]);

            return false;
        }
        $this->logger->info('Created the Pay.com webhook endpoint', ['environment' => $environment, 'webhook_endpoint_id' => $endpoint['id']]);

        return true;
    }

    private function deleteWebhookQuietly(string $environment, string $apiKey, string $id): bool
    {
        if ($apiKey === '') {
            return false;
        }
        try {
            $this->clients->forKey($apiKey, $environment)->deleteWebhookEndpoint($id, 'pay-com-' . bin2hex(random_bytes(16)));

            return true;
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                return true;
            }
            $this->logger->warning('Could not delete a Pay.com webhook endpoint', ['error' => $e->errorCode() ?? $e->httpStatus()]);
        } catch (TransportException $e) {
            $this->logger->warning('Could not delete a Pay.com webhook endpoint', ['error' => \get_class($e)]);
        }

        return false;
    }

    private function revokeQuietly(string $apiKey): bool
    {
        try {
            $this->clients->connect()->revoke($apiKey);

            return true;
        } catch (ConnectException $e) {
            $this->logger->warning('Could not revoke a Pay.com key', ['reason' => $e->reason()]);

            return false;
        }
    }

    /**
     * @return array{type: string, message: string}
     */
    private static function notice(string $type, string $message): array
    {
        return ['type' => $type, 'message' => $message];
    }
}
