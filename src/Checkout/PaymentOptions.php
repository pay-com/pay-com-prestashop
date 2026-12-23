<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Checkout\PaymentMethods;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Which payment options the module gives PrestaShop's payment step (hookPaymentOptions), and their
 * names.
 *
 * With card fields and "Each payment method is its own option" (the default): the card's option
 * (saved cards, the card fields, the drop-in on an SDK without them), one option for each method
 * of the account (AccountMethods::offered(): Apple Pay and Google Pay, then the account's list), and
 * "Other payment methods" for what a session offers beyond those. The merchant can switch single
 * methods off; the wallets go with "Offer Apple Pay and Google Pay as payment methods". Every
 * option pays the cart's one session; the browser hides those whose method the session doesn't
 * offer. Otherwise one option holds the whole form (ALL).
 */
final class PaymentOptions
{
    /** The one option that holds every method: the drop-in, or card fields with the methods listed inside. */
    public const ALL = 'all';

    /** Generic names in English: the module translates them (names()), brand names stay as written. */
    private const GENERIC = ['card', 'mobile', 'bank_account', 'us_bank_account', 'au_bank_account', 'pay_by_bank', 'crypto', 'other'];

    /**
     * The options, in checkout order.
     *
     * @param string[] $offered the account's methods the checkout may show
     * @param string[] $off the methods the merchant switched off
     *
     * @return array<int, array{type: string, wallet: bool}>
     */
    public static function types(bool $separate, bool $walletsInList, array $offered, array $off): array
    {
        if (!$separate) {
            return [['type' => self::ALL, 'wallet' => false]];
        }
        $options = [['type' => PaymentMethods::CARD, 'wallet' => false]];
        foreach (PaymentMethods::optionTypes($offered) as $type) {
            $wallet = PaymentMethods::isWallet($type);
            if (\in_array($type, $off, true) || ($wallet && !$walletsInList)) {
                continue;
            }
            $options[] = ['type' => $type, 'wallet' => $wallet];
        }
        if (!\in_array(PaymentMethods::OTHER, $off, true)) {
            $options[] = ['type' => PaymentMethods::OTHER, 'wallet' => false];
        }

        return $options;
    }

    /**
     * A method's name for its option and the order's payment: the module's translation of a
     * generic one ($translated, from names()), else commerce-core's catalog (brand names as the brand
     * writes them; an unknown type in words).
     *
     * @param array<string, string> $translated
     */
    public static function name(string $type, array $translated = []): string
    {
        return \in_array($type, self::GENERIC, true) && ($translated[$type] ?? '') !== '' ? $translated[$type] : PaymentMethods::name($type);
    }

    /**
     * The generic names in the shop's language (PrestaShop's translations of the module, keyed by
     * this file).
     *
     * @return array<string, string>
     */
    public static function names(\Module $module): array
    {
        return [
            'card' => $module->l('Card', 'paymentoptions'),
            'mobile' => $module->l('Pay by mobile', 'paymentoptions'),
            'bank_account' => $module->l('Bank account', 'paymentoptions'),
            'us_bank_account' => $module->l('US bank account', 'paymentoptions'),
            'au_bank_account' => $module->l('Australian bank account', 'paymentoptions'),
            'pay_by_bank' => $module->l('Pay by bank', 'paymentoptions'),
            'crypto' => $module->l('Crypto', 'paymentoptions'),
            'other' => $module->l('Other payment methods', 'paymentoptions'),
        ];
    }

    /**
     * What the checkout already knows for a payment method's own inputs, by the SDK's field ids
     * (commerce-checkout `prefill`): the customer's email, and the invoice address's names, phone and
     * country. Only what is filled in; the shopper types the rest.
     *
     * @return array<string, string>
     */
    public static function prefill(string $email, string $firstName, string $lastName, string $phone, string $country): array
    {
        return array_filter(array_map('trim', [
            'email' => $email,
            'phone' => $phone,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'country' => $country,
        ]), static function (string $value): bool {
            return $value !== '';
        });
    }

    /**
     * A method option's logo file in the module's copy of commerce-checkout's logos (views/img/logos),
     * by commerce-core's names and aliases; null for the card's option,
     * "Other payment methods" and a method without one.
     */
    public static function logoFile(string $type): ?string
    {
        if ($type === PaymentMethods::CARD || $type === PaymentMethods::OTHER || $type === self::ALL) {
            return null;
        }
        $name = PaymentMethods::logoName($type);

        return $name === null ? null : $name . '.svg';
    }

    /**
     * What the order's payment says: the module's name, and the method when it is known ("Pay.com
     * (PayPal)"). An express order, or a drop-in's, has the module's name alone.
     *
     * @param array<string, string> $translated
     */
    public static function paymentName(string $moduleName, string $method, array $translated = []): string
    {
        if ($method === '' || !PaymentMethods::isType($method) || $method === PaymentMethods::OTHER) {
            return $moduleName;
        }

        return sprintf('%s (%s)', $moduleName, self::name($method, $translated));
    }

    /**
     * The method a Place order request pays with, as the page posted it ('' when unknown: the
     * drop-in has its own list). A wallet pays only with its own button: its sheet opens inside the
     * shopper's tap, which Place order is not, so the order would wait for a payment that can't come.
     *
     * @throws OrderCannotBePaid for a wallet without its button, with $walletMessage ("%s": its name)
     */
    public static function placedMethod(string $posted, bool $fromButton, string $walletMessage): string
    {
        $method = PaymentMethods::isType($posted) ? $posted : '';
        if (PaymentMethods::isWallet($method) && !$fromButton) {
            throw new OrderCannotBePaid(sprintf($walletMessage, PaymentMethods::name($method)));
        }

        return $method;
    }
}
