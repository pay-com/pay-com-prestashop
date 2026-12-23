<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Encrypts the module's secrets (API keys, webhook signing secrets, the cron token) before they
 * reach the configuration table. On PrestaShop: PhpEncryption with the shop's _NEW_COOKIE_KEY_.
 */
interface Encryptor
{
    public function encrypt(string $plaintext): string;

    /** '' when the value can't be decrypted (another shop's key, a damaged value). */
    public function decrypt(string $stored): string;
}
