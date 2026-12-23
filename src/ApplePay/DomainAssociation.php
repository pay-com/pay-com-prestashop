<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\ApplePay;

use PayCom\PrestaShop\Vendor\Commerce\Api\HttpTransport;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Apple Pay's domain association file, served at /.well-known/apple-developer-merchantid-domain-association
 * (controllers/front/applepay.php, through the module's route; a real file at that path wins, the
 * web server serves it first). Pay.com's own copy from the host of the environment's SDK, kept a
 * day (ten minutes after a failed fetch); the one the module ships when there is none.
 */
class DomainAssociation
{
    public const PATH = '/.well-known/apple-developer-merchantid-domain-association';
    private const REFRESH_SECONDS = 86400;
    private const RETRY_SECONDS = 600;

    /** @var Settings */
    private $settings;

    /** @var HttpTransport */
    private $transport;

    /** @var Logger */
    private $logger;

    /** @var string */
    private $directory;

    /** @var string */
    private $bundled;

    public function __construct(Settings $settings, HttpTransport $transport, Logger $logger, ?string $directory = null, ?string $bundled = null)
    {
        $this->settings = $settings;
        $this->transport = $transport;
        $this->logger = $logger;
        $this->directory = $directory ?? _PS_CACHE_DIR_ . 'pay_com_payments';
        $this->bundled = $bundled ?? \dirname(__DIR__, 2) . '/files/apple-developer-merchantid-domain-association';
    }

    public function content(Scope $scope, string $shopHost): string
    {
        $host = $this->host($scope);
        if ($host === '' || $host === strtolower($shopHost)) {
            // No Pay.com host to ask (or it is this shop: a development SDK).
            return $this->bundled();
        }
        $file = $this->directory . '/apple-pay-' . preg_replace('/[^a-z0-9.-]+/', '_', $host) . '.json';
        $kept = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $kept = \is_array($kept) ? $kept : [];
        $stored = isset($kept['content']) && \is_string($kept['content']) && self::valid($kept['content']) ? $kept['content'] : '';
        $now = time();
        $fresh = $stored !== '' && (int) ($kept['fetched_at'] ?? 0) > $now - self::REFRESH_SECONDS;
        $resting = (int) ($kept['failed_at'] ?? 0) > $now - self::RETRY_SECONDS;
        if ($fresh || $resting) {
            return $stored !== '' ? $stored : $this->bundled();
        }
        $fetched = $this->fetch($host);
        $this->keep($file, $fetched !== ''
            ? ['content' => $fetched, 'fetched_at' => $now]
            : ['content' => $stored, 'fetched_at' => (int) ($kept['fetched_at'] ?? 0), 'failed_at' => $now]);
        $content = $fetched !== '' ? $fetched : $stored;

        return $content !== '' ? $content : $this->bundled();
    }

    public static function valid(string $content): bool
    {
        return \strlen($content) >= 64 && \strlen($content) <= 16384 && preg_match('/^[0-9a-f]+$/i', $content) === 1;
    }

    private function host(Scope $scope): string
    {
        $sdk = $this->settings->sdkUrl($scope);

        return parse_url($sdk, PHP_URL_SCHEME) === 'https' ? strtolower((string) parse_url($sdk, PHP_URL_HOST)) : '';
    }

    private function fetch(string $host): string
    {
        try {
            $response = $this->transport->send('GET', 'https://' . $host . self::PATH, ['Accept' => 'text/plain'], null, 3);
        } catch (\Exception $e) {
            $this->logger->warning('Could not fetch Apple Pay\'s domain association file from Pay.com', ['host' => $host]);

            return '';
        }
        $body = trim($response->body);
        if ($response->status !== 200 || !self::valid($body)) {
            $this->logger->warning('Pay.com did not return Apple Pay\'s domain association file', ['host' => $host, 'status' => $response->status]);

            return '';
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function keep(string $file, array $data): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0775, true);
        }
        @file_put_contents($file, (string) json_encode($data), LOCK_EX);
    }

    private function bundled(): string
    {
        $content = is_file($this->bundled) ? trim((string) file_get_contents($this->bundled)) : '';

        return self::valid($content) ? $content : '';
    }
}
