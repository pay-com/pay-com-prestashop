<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * At most 20 new Pay.com sessions (payment or setup) per 15 minutes per shopper. A script can start as
 * a new shopper each time, so an address has a limit too, a much higher one: many shoppers share one
 * (an office, a mobile network, the shop's own proxy). Only hashes are kept, in pay_com_rate_limit. The
 * cron and the command line are never limited.
 */
class SessionLimit
{
    public const MAX = 20;
    public const MAX_PER_ADDRESS = 500;
    public const WINDOW = 900;
    private const TABLE = 'pay_com_rate_limit';

    /** @var string */
    private $address;

    /** @var bool */
    private $enabled;

    public function __construct(?string $remoteAddress = null, ?bool $enabled = null)
    {
        $this->enabled = $enabled ?? (\PHP_SAPI !== 'cli');
        // The visitor's own address when the shop is behind a proxy, as PrestaShop reads it.
        $this->address = $remoteAddress ?? ($this->enabled ? (string) \Tools::getRemoteAddr() : '');
    }

    /**
     * @param string $shopper their customer reference
     *
     * @throws TooManySessions
     */
    public function hit(string $shopper): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->count('shopper|' . $shopper, self::MAX);
        if ($this->address !== '') {
            $this->count('address|' . $this->address, self::MAX_PER_ADDRESS);
        }
    }

    /**
     * @throws TooManySessions
     */
    private function count(string $who, int $max): void
    {
        $db = \Db::getInstance();
        $now = time();
        $secret = \defined('_COOKIE_KEY_') ? (string) \constant('_COOKIE_KEY_') : '';
        $bucket = hash('sha256', $secret . '|' . $who);
        $row = $db->getRow('SELECT hits, window_ends FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE bucket = \'' . $bucket . '\'', false);
        if (!\is_array($row) || $row === [] || (int) $row['window_ends'] < $now) {
            $db->insert(self::TABLE, ['bucket' => $bucket, 'hits' => 1, 'window_ends' => $now + self::WINDOW], false, true, \Db::REPLACE);
            if (random_int(1, 50) === 1) {
                $db->delete(self::TABLE, 'window_ends < ' . ($now - self::WINDOW));
            }

            return;
        }
        if ((int) $row['hits'] >= $max) {
            throw new TooManySessions('Too many payment attempts. Please wait a few minutes and try again.');
        }
        $db->execute('UPDATE `' . _DB_PREFIX_ . self::TABLE . '` SET hits = hits + 1 WHERE bucket = \'' . $bucket . '\'');
    }
}
