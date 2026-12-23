<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * PrestaShop's own encryption (defuse/php-encryption through PhpEncryption) with the shop's
 * _NEW_COOKIE_KEY_ from app/config/parameters.php, which never reaches the database.
 */
final class PsEncryptor implements Encryptor
{
    /** @var \PhpEncryption|null */
    private $cipher;

    public function encrypt(string $plaintext): string
    {
        return (string) $this->cipher()->encrypt($plaintext);
    }

    public function decrypt(string $stored): string
    {
        try {
            $plain = $this->cipher()->decrypt($stored);
        } catch (\Exception $e) {
            return '';
        }

        return is_string($plain) ? $plain : '';
    }

    private function cipher(): \PhpEncryption
    {
        if ($this->cipher === null) {
            $this->cipher = new \PhpEncryption((string) \constant('_NEW_COOKIE_KEY_'));
        }

        return $this->cipher;
    }
}
