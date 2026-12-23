<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Config\Encryptor;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * pay_com_cart_session. The client secret and the return token are encrypted.
 */
final class DbSessionStore implements SessionStore
{
    private const TABLE = 'pay_com_cart_session';

    /** @var Encryptor */
    private $encryptor;

    public function __construct(Encryptor $encryptor)
    {
        $this->encryptor = $encryptor;
    }

    public function get(string $slot, string $owner): ?StoredSession
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE slot = \'' . pSQL($slot) . '\' AND owner = \'' . pSQL($owner) . '\''
        );
        if (!\is_array($row) || $row === [] || !hash_equals((string) $row['owner'], $owner)) {
            return null;
        }
        $secret = $this->encryptor->decrypt((string) $row['client_secret']);
        $token = $this->encryptor->decrypt((string) $row['return_token']);
        if ($secret === '' || $token === '') {
            return null;
        }

        return new StoredSession(
            (string) $row['session_id'],
            $secret,
            $token,
            (int) $row['id_shop'],
            (int) $row['id_cart'],
            (int) $row['amount'],
            (string) $row['currency'],
            (string) $row['customer_reference'],
            (string) $row['save_card'],
            (string) $row['environment'],
            // 0: stored before the module kept the time.
            (int) ($row['created_at'] ?? 0) > 0 ? (int) $row['created_at'] : null
        );
    }

    public function put(string $slot, string $owner, StoredSession $session): void
    {
        \Db::getInstance()->insert(self::TABLE, [
            'slot' => pSQL($slot),
            'owner' => pSQL($owner),
            'id_shop' => $session->shopId,
            'id_cart' => $session->cartId,
            'session_id' => pSQL($session->sessionId),
            'client_secret' => pSQL($this->encryptor->encrypt($session->clientSecret)),
            'return_token' => pSQL($this->encryptor->encrypt($session->returnToken)),
            'amount' => $session->amount,
            'currency' => pSQL($session->currency),
            'customer_reference' => pSQL($session->customerReference),
            'save_card' => pSQL($session->saveCard),
            'environment' => pSQL($session->environment),
            'created_at' => (int) $session->createdAt,
            'date_upd' => date('Y-m-d H:i:s'),
        ], false, true, \Db::REPLACE);
    }

    public function forget(string $slot, string $owner): void
    {
        \Db::getInstance()->delete(self::TABLE, 'slot = \'' . pSQL($slot) . '\' AND owner = \'' . pSQL($owner) . '\'');
    }

    public function forgetSession(string $sessionId): void
    {
        \Db::getInstance()->delete(self::TABLE, 'session_id = \'' . pSQL($sessionId) . '\'');
    }
}
