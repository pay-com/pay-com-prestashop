<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

use PayCom\PrestaShop\Vendor\Commerce\Api\Environment;
use PayCom\PrestaShop\Vendor\Commerce\Connect\Connection;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The API keys and webhook signing secrets, per stack (Pay.com's hosts), environment (live
 * or sandbox) and scope (all shops or one shop). Secrets are encrypted (Encryptor) before they
 * reach the configuration table, as PAY_COM_<STACK>_<ENVIRONMENT>_<FIELD>; nothing here is ever
 * shown again, only its last four characters.
 *
 * Where each key and webhook endpoint was set up (the shop's host and path) is kept with it, so a
 * copy of the database on another address (a clone, a staging shop) never revokes or deletes them.
 */
class Credentials
{
    public const API_KEY = 'API_KEY';
    public const WEBHOOK_SECRET = 'WEBHOOK_SECRET';
    public const WEBHOOK_SECRET_PREVIOUS = 'WEBHOOK_SECRET_PREVIOUS';

    public const SOURCE_CONNECT = 'connect';
    public const SOURCE_MANUAL = 'manual';

    private const SECRETS = [self::API_KEY, self::WEBHOOK_SECRET, self::WEBHOOK_SECRET_PREVIOUS];

    /** Pay.com retries an event for about a day with its original signature. */
    public const REPLACED_SECRET_KEPT_FOR = 86400;

    /** @var ConfigStore */
    private $config;

    /** @var Encryptor */
    private $encryptor;

    /** @var Deployment */
    private $deployment;

    /** @var callable(): int */
    private $now;

    public function __construct(ConfigStore $config, Encryptor $encryptor, Deployment $deployment, ?callable $now = null)
    {
        $this->config = $config;
        $this->encryptor = $encryptor;
        $this->deployment = $deployment;
        $this->now = $now ?? 'time';
    }

    public function get(string $environment, string $field, Scope $scope): string
    {
        $raw = $this->plain($environment, $field, $scope);

        return $raw === '' ? '' : trim($this->encryptor->decrypt($raw));
    }

    /** A value is saved but can't be decrypted (the database was copied from another shop). */
    public function unreadable(string $environment, string $field, Scope $scope): bool
    {
        return $this->plain($environment, $field, $scope) !== '' && $this->get($environment, $field, $scope) === '';
    }

    /** The last four characters, for the write-only fields. */
    public function hint(string $environment, string $field, Scope $scope): string
    {
        $value = $this->get($environment, $field, $scope);

        return \strlen($value) >= 12 ? substr($value, -4) : '';
    }

    /** Whether this scope has a value of its own (not inherited from all shops). */
    public function ownedBy(string $environment, string $field, Scope $scope): bool
    {
        return $this->config->own($this->path($environment, $field), $scope) !== null;
    }

    public function keySource(string $environment, Scope $scope): string
    {
        if ($this->plain($environment, self::API_KEY, $scope) === '') {
            return '';
        }

        return $this->plain($environment, 'KEY_SOURCE', $scope) === self::SOURCE_CONNECT ? self::SOURCE_CONNECT : self::SOURCE_MANUAL;
    }

    /** @return array<string, mixed>|null what Connect said about the key (merchant, workspace) */
    public function connection(string $environment, Scope $scope): ?array
    {
        if ($this->keySource($environment, $scope) !== self::SOURCE_CONNECT) {
            return null;
        }
        $decoded = json_decode($this->plain($environment, 'CONNECTION', $scope), true);

        return \is_array($decoded) ? $decoded : null;
    }

    public function saveConnection(string $environment, Connection $connection, Scope $scope, string $site): void
    {
        if ($connection->apiKey === null) {
            throw new \InvalidArgumentException('The connection has no API key.');
        }
        $this->put($environment, self::API_KEY, $connection->apiKey, $scope);
        $this->write($environment, 'KEY_SOURCE', self::SOURCE_CONNECT, $scope);
        $this->write($environment, 'CONNECTION', (string) json_encode($connection->withoutKey()->toArray()), $scope);
        $this->write($environment, 'KEY_SITE', $site, $scope);
    }

    /** The key was connected on this very shop address (host and path), not on a copy's original. */
    public function keyConnectedHere(string $environment, Scope $scope, string $site): bool
    {
        $stored = $this->plain($environment, 'KEY_SITE', $scope);

        return $stored !== '' && hash_equals($stored, $site);
    }

    public function keySite(string $environment, Scope $scope): string
    {
        return $this->plain($environment, 'KEY_SITE', $scope);
    }

    public function webhookEndpointHere(string $environment, Scope $scope, string $url): bool
    {
        $stored = $this->plain($environment, 'WEBHOOK_URL', $scope);

        return $stored !== '' && hash_equals($stored, $url);
    }

    public function previousSecretUntil(string $environment, Scope $scope): ?int
    {
        $until = $this->plain($environment, 'WEBHOOK_SECRET_PREVIOUS_UNTIL', $scope);

        return ctype_digit($until) ? (int) $until : null;
    }

    /**
     * A key typed in the settings (already checked against the API). It replaces a connected key, so
     * what Connect said about the old one goes; the site is recorded like Connect's.
     */
    public function saveManualKey(string $environment, string $apiKey, Scope $scope, string $site): void
    {
        $this->put($environment, self::API_KEY, $apiKey, $scope);
        $this->write($environment, 'KEY_SOURCE', self::SOURCE_MANUAL, $scope);
        $this->delete($environment, 'CONNECTION', $scope);
        $this->write($environment, 'KEY_SITE', $site, $scope);
    }

    /** A webhook signing secret typed in the settings: the one it replaces verifies another day. */
    public function saveSecret(string $environment, string $field, string $value, Scope $scope): void
    {
        if ($field === self::API_KEY) {
            throw new \InvalidArgumentException('Use saveManualKey() or saveConnection() for API keys.');
        }
        if ($field === self::WEBHOOK_SECRET) {
            $this->retireCurrentSecret($environment, $value, $scope);
        }
        $this->put($environment, $field, $value, $scope);
    }

    public function webhookEndpoint(string $environment, Scope $scope): string
    {
        return $this->plain($environment, 'WEBHOOK_ENDPOINT', $scope);
    }

    public function saveWebhookEndpoint(string $environment, string $id, string $secret, Scope $scope, string $url): void
    {
        $this->retireCurrentSecret($environment, $secret, $scope);
        $this->put($environment, self::WEBHOOK_SECRET, $secret, $scope);
        $this->write($environment, 'WEBHOOK_ENDPOINT', $id, $scope);
        $this->write($environment, 'WEBHOOK_URL', $url, $scope);
    }

    public function forgetWebhookEndpoint(string $environment, Scope $scope): void
    {
        foreach (['WEBHOOK_ENDPOINT', 'WEBHOOK_URL', self::WEBHOOK_SECRET, self::WEBHOOK_SECRET_PREVIOUS, 'WEBHOOK_SECRET_PREVIOUS_UNTIL'] as $field) {
            $this->delete($environment, $field, $scope);
        }
    }

    public function forgetKey(string $environment, Scope $scope): void
    {
        foreach ([self::API_KEY, 'KEY_SOURCE', 'CONNECTION', 'KEY_SITE'] as $field) {
            $this->delete($environment, $field, $scope);
        }
    }

    /**
     * The secrets a webhook may be signed with: the current one, and the one it replaced for a day.
     *
     * @return string[]
     */
    public function webhookSecrets(string $environment, Scope $scope): array
    {
        $secrets = [];
        $current = $this->get($environment, self::WEBHOOK_SECRET, $scope);
        if ($current !== '') {
            $secrets[] = $current;
        }
        $until = $this->previousSecretUntil($environment, $scope);
        $previous = $this->get($environment, self::WEBHOOK_SECRET_PREVIOUS, $scope);
        if ($previous !== '' && $until !== null && $until > ($this->now)()) {
            $secrets[] = $previous;
        }

        return array_values(array_unique($secrets));
    }

    public function path(string $environment, string $field): string
    {
        if (!Environment::isValid($environment)) {
            throw new \InvalidArgumentException('Unknown Pay.com environment.');
        }

        return strtoupper('PAY_COM_' . $this->deployment->stack()->name() . '_' . $environment . '_' . $field);
    }

    private function retireCurrentSecret(string $environment, string $replacement, Scope $scope): void
    {
        $current = $this->get($environment, self::WEBHOOK_SECRET, $scope);
        if ($current === '' || hash_equals($current, trim($replacement))) {
            return;
        }
        $this->put($environment, self::WEBHOOK_SECRET_PREVIOUS, $current, $scope);
        $this->write($environment, 'WEBHOOK_SECRET_PREVIOUS_UNTIL', (string) (($this->now)() + self::REPLACED_SECRET_KEPT_FOR), $scope);
    }

    private function put(string $environment, string $field, string $value, Scope $scope): void
    {
        if (!\in_array($field, self::SECRETS, true)) {
            throw new \InvalidArgumentException('Unknown credential.');
        }
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException('Empty credential.');
        }
        $this->write($environment, $field, $this->encryptor->encrypt($value), $scope);
    }

    private function write(string $environment, string $field, string $value, Scope $scope): void
    {
        $this->config->set($this->path($environment, $field), $value, $scope);
    }

    private function delete(string $environment, string $field, Scope $scope): void
    {
        $this->config->delete($this->path($environment, $field), $scope);
    }

    private function plain(string $environment, string $field, Scope $scope): string
    {
        return trim($this->config->get($this->path($environment, $field), $scope));
    }
}
