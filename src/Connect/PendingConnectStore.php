<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Connect;

use PayCom\PrestaShop\Config\ConfigStore;
use PayCom\PrestaShop\Config\Encryptor;
use PayCom\PrestaShop\Config\Scope;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The state and PKCE verifier of a Connect in progress, server-side, per employee, encrypted, for
 * 15 minutes and used once.
 */
class PendingConnectStore
{
    /** @var ConfigStore */
    private $config;

    /** @var Encryptor */
    private $encryptor;

    public function __construct(ConfigStore $config, Encryptor $encryptor)
    {
        $this->config = $config;
        $this->encryptor = $encryptor;
    }

    /**
     * @param array<string, mixed> $pending
     */
    public function put(int $employeeId, array $pending): void
    {
        $this->config->set(self::key($employeeId), $this->encryptor->encrypt((string) json_encode($pending)), Scope::all());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function take(int $employeeId): ?array
    {
        $stored = $this->config->get(self::key($employeeId), Scope::all());
        $this->config->delete(self::key($employeeId), Scope::all());
        if ($stored === '') {
            return null;
        }
        $decoded = json_decode($this->encryptor->decrypt($stored), true);

        return \is_array($decoded) ? $decoded : null;
    }

    private static function key(int $employeeId): string
    {
        return 'PAY_COM_CONNECT_PENDING_' . $employeeId;
    }
}
