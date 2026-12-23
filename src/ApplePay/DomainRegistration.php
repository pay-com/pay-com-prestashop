<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\ApplePay;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Api\NoKeyReason;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Config\Credentials;
use PayCom\PrestaShop\Config\NoKeyMessages;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Connect\ShopUrls;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The back office's Apple Pay domain block: whether Pay.com registered the shop's domain for each
 * environment with a key (asked at most every ten minutes), and Register domain. Warns when Apple
 * can't check the shop: not HTTPS, or not at the root of its domain.
 */
class DomainRegistration
{
    private const STATUS_TTL = 600;
    private const LABELS = ['sandbox' => 'Sandbox', 'live' => 'Live'];

    /** @var ClientFactory */
    private $clients;

    /** @var Credentials */
    private $credentials;

    /** @var ShopUrls */
    private $urls;

    /** @var Logger */
    private $logger;

    /** @var string */
    private $directory;

    /** @var callable(): array<int, string> the modules whose route answers the file's path before this one */
    private $ahead;

    /** @var string */
    private $rootFile;

    /** @var NoKeyMessages */
    private $noKey;

    public function __construct(ClientFactory $clients, Credentials $credentials, ShopUrls $urls, Logger $logger, ?string $directory = null, ?callable $ahead = null, ?string $rootFile = null, ?NoKeyMessages $noKey = null)
    {
        $this->clients = $clients;
        $this->credentials = $credentials;
        $this->urls = $urls;
        $this->logger = $logger;
        $this->directory = $directory ?? _PS_CACHE_DIR_ . 'pay_com_payments';
        $this->ahead = $ahead ?? [self::class, 'routesAhead'];
        $this->rootFile = $rootFile ?? (\defined('_PS_ROOT_DIR_') ? \constant('_PS_ROOT_DIR_') . DomainAssociation::PATH : '');
        // The module's English, as on the production stack (no Connect); Services passes the translated texts.
        $this->noKey = $noKey ?? new NoKeyMessages(null, false);
    }

    /**
     * Other modules that serve their own Apple Pay file at the same path (PrestaShop Checkout's
     * Apple Pay, say) and come first on the moduleRoutes hook: theirs is what Apple gets.
     *
     * @return array<int, string>
     */
    public static function routesAhead(): array
    {
        $answers = \Hook::exec('moduleRoutes', [], null, true, false);
        $ahead = [];
        foreach (\is_array($answers) ? $answers : [] as $module => $routes) {
            if ($module === 'pay_com_payments') {
                break;
            }
            foreach (\is_array($routes) ? $routes : [] as $route) {
                if (\is_array($route) && trim((string) ($route['rule'] ?? ''), '/') === ltrim(DomainAssociation::PATH, '/')) {
                    $ahead[] = (string) $module;
                }
            }
        }

        return array_values(array_unique($ahead));
    }

    public function domain(Scope $scope): string
    {
        return strtolower((string) parse_url($this->urls->siteUrl($scope), PHP_URL_HOST));
    }

    /**
     * @return array{domain: string, file_url: string, warnings: array<int, string>, environments: array<string, array{label: string, has_key: bool, registered: bool, error: string}>}
     */
    public function status(Scope $scope): array
    {
        $url = $this->urls->siteUrl($scope);
        $warnings = [];
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $warnings[] = 'The shop isn\'t on HTTPS: Apple Pay needs it.';
        }
        if (trim((string) parse_url($url, PHP_URL_PATH), '/') !== '') {
            $warnings[] = 'The shop isn\'t at the root of its domain: Apple only checks ' . $this->fileUrl($scope) . '.';
        }
        if ($this->rootFile !== '' && is_file($this->rootFile)) {
            $warnings[] = 'The web server answers ' . $this->fileUrl($scope) . ' with the file at ' . DomainAssociation::PATH . ' on the server, not the module: it must be Pay.com\'s for Apple Pay through Pay.com, or be removed.';
        }
        foreach (($this->ahead)() as $module) {
            $warnings[] = 'The ' . $module . ' module serves its own Apple Pay file at ' . $this->fileUrl($scope) . ' before this module does, so Apple Pay through Pay.com won\'t verify. Turn off that module\'s Apple Pay, or move Pay.com above it on the moduleRoutes hook (Design > Positions).';
        }
        $environments = [];
        foreach (self::LABELS as $environment => $label) {
            $registered = $this->registered($environment, $scope);
            $environments[$environment] = [
                'label' => $label,
                'has_key' => $this->credentials->get($environment, Credentials::API_KEY, $scope) !== '',
                'registered' => $registered === true,
                'error' => '',
            ];
        }

        return ['domain' => $this->domain($scope), 'file_url' => $this->fileUrl($scope), 'warnings' => $warnings, 'environments' => $environments];
    }

    /**
     * @return array{type: string, message: string}
     */
    public function register(string $environment, Scope $scope): array
    {
        if (!isset(self::LABELS[$environment])) {
            return ['type' => 'error', 'message' => 'Choose sandbox or live.'];
        }
        $apiKey = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        $domain = $this->domain($scope);
        if ($apiKey === '') {
            // Which environment has no key, and the ways out, rather than "Connect Pay.com first." on a connected shop.
            return ['type' => 'error', 'message' => $this->noKey->message((string) NoKeyReason::of(
                $environment,
                $this->credentials->get(Environment::SANDBOX, Credentials::API_KEY, $scope) !== '',
                $this->credentials->get(Environment::LIVE, Credentials::API_KEY, $scope) !== ''
            ))];
        }
        if ($domain === '') {
            return ['type' => 'error', 'message' => 'This shop has no domain to register.'];
        }
        $ok = false;
        try {
            $this->clients->forKey($apiKey, $environment)->registerPaymentMethodDomains([$domain], 'pay-com-' . bin2hex(random_bytes(16)));
            $ok = true;
            $message = 'Apple Pay can now run on ' . $domain . '.';
        } catch (ApiException $e) {
            $message = $this->explain($e, $scope);
        } catch (TransportException $e) {
            $message = 'Could not reach Pay.com. Try again.';
        }
        @unlink($this->cacheFile($environment, $apiKey));
        $this->logger->info('Apple Pay domain registration', ['domain' => $domain, 'environment' => $environment, 'ok' => $ok]);

        return ['type' => $ok ? 'success' : 'error', 'message' => $message];
    }

    private function registered(string $environment, Scope $scope): ?bool
    {
        $apiKey = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        if ($apiKey === '') {
            return null;
        }
        $file = $this->cacheFile($environment, $apiKey);
        $cached = is_file($file) && filemtime($file) > time() - self::STATUS_TTL ? json_decode((string) file_get_contents($file), true) : null;
        if (!\is_array($cached)) {
            try {
                $cached = array_map('strtolower', $this->clients->forKey($apiKey, $environment)->listPaymentMethodDomains());
            } catch (ApiException|TransportException $e) {
                return null;
            }
            if (!is_dir($this->directory)) {
                @mkdir($this->directory, 0775, true);
            }
            @file_put_contents($file, (string) json_encode($cached), LOCK_EX);
        }

        return \in_array($this->domain($scope), $cached, true);
    }

    private function fileUrl(Scope $scope): string
    {
        return 'https://' . $this->domain($scope) . DomainAssociation::PATH;
    }

    private function explain(ApiException $e, Scope $scope): string
    {
        foreach ($e->details() as $detail) {
            if (\is_array($detail) && isset($detail['message']) && \is_scalar($detail['message'])) {
                return 'Apple could not verify ' . $this->domain($scope) . ': ' . $detail['message']
                    . (isset($detail['status_code']) ? ' (HTTP ' . (int) $detail['status_code'] . ')' : '')
                    . '. Check that ' . $this->fileUrl($scope) . ' opens over HTTPS and shows the file.';
            }
        }
        if (\in_array($e->httpStatus(), [401, 403], true)) {
            return 'Pay.com refused the request. Check that Apple Pay is on for your Pay.com account.';
        }

        return 'Pay.com could not register the domain: ' . \PayCom\PrestaShop\Vendor\Commerce\Support\Redact::text($e->getMessage());
    }

    private function cacheFile(string $environment, string $apiKey): string
    {
        return $this->directory . '/apple-pay-domains-' . $environment . '-' . substr(hash('sha256', $apiKey), 0, 16) . '.json';
    }
}
