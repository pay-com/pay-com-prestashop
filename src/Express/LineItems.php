<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Express;

use PayCom\PrestaShop\Vendor\Commerce\Support\Money;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The wallet sheet's lines from a cart's totals (minor units): items, shipping, fees and tax that
 * always add up to the total, and never a negative line. Discounts beyond the items come off
 * shipping, then tax.
 */
final class LineItems
{
    /**
     * @param array{subtotal: int, discount: int, shipping: int, tax: int, total: int} $amounts discount is negative or 0
     * @param array{items: string, shipping: string, fees: string, tax: string} $labels
     *
     * @return array<int, array{label: string, amount: string, kind?: string}>
     */
    public static function build(array $amounts, bool $shippingLine, array $labels, string $currency): array
    {
        $total = max(0, $amounts['total']);
        $shipping = max(0, $amounts['shipping']);
        $tax = max(0, $amounts['tax']);
        $items = $amounts['subtotal'] + min(0, $amounts['discount']);
        $fees = 0;
        $rest = $total - $items - $shipping - $tax;
        if ($rest > 0) {
            // Gift wrapping, a module's fee.
            $fees = $rest;
        } else {
            $items += $rest;
        }
        if ($items < 0) {
            $shipping += $items;
            $items = 0;
        }
        if ($shipping < 0) {
            $tax += $shipping;
            $shipping = 0;
        }
        $tax = max(0, $tax);
        $lines = [['label' => $labels['items'], 'amount' => Money::fromMinorUnits($items, $currency), 'kind' => 'subtotal']];
        if ($shippingLine || $shipping > 0) {
            $lines[] = ['label' => $labels['shipping'], 'amount' => Money::fromMinorUnits($shipping, $currency), 'kind' => 'shipping'];
        }
        if ($fees > 0) {
            $lines[] = ['label' => $labels['fees'], 'amount' => Money::fromMinorUnits($fees, $currency)];
        }
        if ($tax > 0) {
            $lines[] = ['label' => $labels['tax'], 'amount' => Money::fromMinorUnits($tax, $currency), 'kind' => 'tax'];
        }

        return $lines;
    }
}
