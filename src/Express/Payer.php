<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Express;

use PayCom\PrestaShop\Checkout\OrderCannotBePaid;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What the wallet sheet collected, as PrestaShop wants it: the location a quote is priced at, the
 * order's addresses (the customer's, alias "Express checkout"), and a guest customer for a visitor
 * who isn't signed in. Refuses what PrestaShop's own checkout would refuse (a country it doesn't
 * sell to, a missing state or postcode, one that needs an identification number).
 */
class Payer
{
    /**
     * The location of a (partial) wallet address; null when the store doesn't sell there.
     *
     * @param array<string, mixed> $address
     *
     * @return array{id_country: int, id_state: int, postcode: string, city: string}|null
     */
    public function location(array $address): ?array
    {
        $countryId = (int) \Country::getByIso(strtoupper(self::text($address['country'] ?? '')), true);
        if ($countryId <= 0) {
            return null;
        }
        $country = new \Country($countryId);
        if (!\Validate::isLoadedObject($country) || !$country->active) {
            return null;
        }
        $postcode = strtoupper(self::text($address['postalCode'] ?? ''));

        return [
            'id_country' => $countryId,
            'id_state' => $country->contains_states ? self::state(self::text($address['state'] ?? ''), $countryId) : 0,
            'postcode' => \Validate::isPostCode($postcode) ? $postcode : '',
            'city' => self::text($address['city'] ?? ''),
        ];
    }

    /**
     * Saves the order's address for the customer.
     *
     * @param array<string, mixed> $input
     *
     * @throws OrderCannotBePaid
     */
    public function address(array $input, \Customer $customer, string $name, string $phone, string $alias): \Address
    {
        $location = $this->location($input);
        if ($location === null) {
            throw new OrderCannotBePaid('We don\'t ship to this address.');
        }
        $country = new \Country($location['id_country']);
        if ($country->contains_states && $location['id_state'] <= 0) {
            throw new OrderCannotBePaid('Please choose an address with a state or region.');
        }
        if ($country->need_zip_code && ($location['postcode'] === '' || !$country->checkZipCode($location['postcode']))) {
            throw new OrderCannotBePaid('Please choose an address with a valid postcode.');
        }
        if ($country->need_identification_number) {
            throw new OrderCannotBePaid('Orders to this country need an identification number. Please use the checkout.');
        }
        $line1 = self::text($input['line1'] ?? '');
        if ($line1 === '' || $location['city'] === '' || !\Validate::isAddress($line1) || !\Validate::isCityName($location['city'])) {
            throw new OrderCannotBePaid('Please choose a complete address.');
        }
        $line2 = self::text($input['line2'] ?? '');
        [$first, $last] = self::names(self::text($input['name'] ?? '') ?: $name, $customer);
        $address = new \Address();
        $address->id_customer = (int) $customer->id;
        $address->alias = mb_substr($alias, 0, 32);
        $address->firstname = $first;
        $address->lastname = $last;
        $address->address1 = mb_substr($line1, 0, 128);
        $address->address2 = \Validate::isAddress($line2) ? mb_substr($line2, 0, 128) : '';
        $address->city = mb_substr($location['city'], 0, 64);
        $address->postcode = $location['postcode'];
        $address->id_country = $location['id_country'];
        $address->id_state = $location['id_state'];
        $phone = self::phone($phone);
        if ($phone !== '' && \Validate::isPhoneNumber($phone)) {
            $address->phone = $phone;
            $address->phone_mobile = $phone;
        }
        $address->add();

        return $address;
    }

    /**
     * A guest customer for the order (as PrestaShop's guest checkout makes one).
     *
     * @throws OrderCannotBePaid
     */
    public function guest(\Context $context, string $email, string $name): \Customer
    {
        $email = strtolower(self::text($email));
        if (!\Validate::isEmail($email)) {
            throw new OrderCannotBePaid('We need your email address for the order. Please try again.');
        }
        [$first, $last] = self::names($name, null);
        $group = (int) \Configuration::get('PS_GUEST_GROUP');
        $customer = new \Customer();
        $customer->firstname = $first;
        $customer->lastname = $last;
        $customer->email = $email;
        $customer->is_guest = true;
        $customer->active = true;
        $customer->newsletter = false;
        $customer->optin = false;
        $customer->id_shop = (int) $context->shop->id;
        $customer->id_shop_group = (int) $context->shop->id_shop_group;
        $customer->id_lang = (int) $context->language->id;
        $customer->id_default_group = $group;
        $customer->groupBox = [$group];
        /** @var \PrestaShop\PrestaShop\Core\Crypto\Hashing $hashing */
        $hashing = \PrestaShop\PrestaShop\Adapter\ServiceLocator::get('\\PrestaShop\\PrestaShop\\Core\\Crypto\\Hashing');
        $customer->passwd = $hashing->hash(bin2hex(random_bytes(16)));
        $customer->add();

        return $customer;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function splitName(string $name): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $cut = mb_strrpos($name, ' ');
        if ($cut === false) {
            return [$name, $name];
        }

        return [mb_substr($name, 0, $cut), mb_substr($name, $cut + 1)];
    }

    /** @param mixed $value */
    public static function text($value): string
    {
        if (!\is_scalar($value)) {
            return '';
        }
        $text = strip_tags((string) $value);
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 255);
    }

    /**
     * First and last names PrestaShop accepts (no digits or symbols); the customer's own when the
     * sheet gave none.
     *
     * @return array{0: string, 1: string}
     */
    private static function names(string $name, ?\Customer $customer): array
    {
        $clean = trim((string) preg_replace('/[0-9!<>,;?=+()@#"°{}_$%:\/\\\\*^]+/u', ' ', $name));
        [$first, $last] = self::splitName($clean);
        if ($customer !== null && ($first === '' || $last === '')) {
            return [(string) $customer->firstname, (string) $customer->lastname];
        }
        $first = mb_substr($first !== '' ? $first : 'Customer', 0, 255);
        $last = mb_substr($last !== '' ? $last : $first, 0, 255);

        return [$first, $last];
    }

    private static function state(string $state, int $countryId): int
    {
        if ($state === '') {
            return 0;
        }
        // "TX", "US-TX" or "Texas".
        $iso = strtoupper((string) preg_replace('/^[A-Z]{2}-/i', '', $state));
        $id = (int) \State::getIdByIso($iso, $countryId);
        if ($id > 0) {
            return $id;
        }
        $id = (int) \State::getIdByName($state);

        return $id > 0 && (int) (new \State($id))->id_country === $countryId ? $id : 0;
    }

    private static function phone(string $phone): string
    {
        return trim((string) preg_replace('/[^0-9+\-(). ]/', '', self::text($phone)));
    }
}
