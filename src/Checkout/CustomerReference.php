<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The customer_reference_id every session carries: random, never the email or the customer id (two
 * shops on one Pay.com account both have a customer 1). A registered customer's is kept in
 * pay_com_customer, so their saved cards follow them; a guest's lives in their cookie only.
 */
class CustomerReference
{
    private const TABLE = 'pay_com_customer';
    public const COOKIE = 'pay_com_guest_reference';

    /** @var (callable(int): ?string)|null for tests */
    private $find;

    /** @var (callable(int, string): void)|null for tests */
    private $store;

    public function __construct(?callable $find = null, ?callable $store = null)
    {
        $this->find = $find;
        $this->store = $store;
    }

    /**
     * @param \Cookie|null $cookie where a guest's reference is kept
     */
    public function current(int $customerId, bool $registered, $cookie = null): string
    {
        if ($customerId > 0 && $registered) {
            return $this->forCustomer($customerId);
        }
        $stored = $cookie !== null ? \PayCom\PrestaShop\Support\CookieValue::get($cookie, self::COOKIE) : '';
        if (preg_match('/^ps-guest-[0-9a-f]{32}$/', $stored)) {
            return $stored;
        }
        $reference = 'ps-guest-' . bin2hex(random_bytes(16));
        if ($cookie !== null) {
            \PayCom\PrestaShop\Support\CookieValue::set($cookie, self::COOKIE, $reference);
        }

        return $reference;
    }

    public function forCustomer(int $customerId): string
    {
        $existing = $this->find !== null ? ($this->find)($customerId) : $this->lookup($customerId);
        if ($existing !== null && $existing !== '') {
            return $existing;
        }
        $reference = 'ps-cust-' . self::uuid();
        if ($this->store !== null) {
            ($this->store)($customerId, $reference);

            return $reference;
        }
        // Two requests at once: the first one's reference wins (the primary key is the customer).
        \Db::getInstance()->insert(self::TABLE, [
            'id_customer' => $customerId,
            'customer_reference' => pSQL($reference),
            'date_add' => date('Y-m-d H:i:s'),
        ], false, true, \Db::INSERT_IGNORE);

        return (string) $this->lookup($customerId);
    }

    /** The registered customer a reference belongs to, 0 when none. */
    public function customerOf(string $reference): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT id_customer FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE customer_reference = \'' . pSQL($reference) . '\''
        );
    }

    private function lookup(int $customerId): ?string
    {
        $value = \Db::getInstance()->getValue(
            'SELECT customer_reference FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_customer = ' . (int) $customerId
        );

        return \is_string($value) && $value !== '' ? $value : null;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
