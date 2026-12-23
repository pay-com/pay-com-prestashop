<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Order\OrderView;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class PsOrderFields implements OrderFields
{
    public function customerDetails(OrderView $order): array
    {
        $psOrder = new \Order($order->id);
        $customer = new \Customer((int) $psOrder->id_customer);
        $details = [];
        $invoice = new \Address((int) $psOrder->id_address_invoice);
        if (\Validate::isLoadedObject($invoice)) {
            $details['billing_details'] = array_filter([
                'name' => self::name($invoice),
                'email' => (string) $customer->email,
                'phone' => self::phone($invoice),
                'address' => self::address($invoice),
            ]);
        }
        $carrier = new \Carrier((int) $psOrder->id_carrier);
        $delivery = new \Address((int) $psOrder->id_address_delivery);
        if (!$psOrder->isVirtual() && \Validate::isLoadedObject($delivery) && \Validate::isLoadedObject($carrier)) {
            $details['shipping'] = array_filter([
                'name' => self::name($delivery),
                'phone' => self::phone($delivery),
                'address' => self::address($delivery),
            ]);
        }

        return $details;
    }

    public function siteUrl(int $shopId): string
    {
        $shop = new \Shop($shopId);

        return \Validate::isLoadedObject($shop) ? (string) $shop->getBaseURL(true) : '';
    }

    public function returnUrl(string $token, int $shopId): string
    {
        return \Context::getContext()->link->getModuleLink('pay_com_payments', 'return', ['t' => $token], true, null, $shopId);
    }

    private static function name(\Address $address): string
    {
        return trim((string) $address->firstname . ' ' . (string) $address->lastname);
    }

    private static function phone(\Address $address): string
    {
        return (string) ($address->phone_mobile ?: $address->phone);
    }

    /**
     * @return array<string, string>
     */
    private static function address(\Address $address): array
    {
        $country = new \Country((int) $address->id_country);
        $state = (int) $address->id_state > 0 ? new \State((int) $address->id_state) : null;

        return array_filter([
            'line1' => (string) $address->address1,
            'line2' => (string) $address->address2,
            'city' => (string) $address->city,
            'state' => $state !== null ? (string) $state->iso_code : '',
            'country' => (string) $country->iso_code,
            'postal_code' => (string) $address->postcode,
        ], static function (string $value): bool {
            return $value !== '';
        });
    }
}
