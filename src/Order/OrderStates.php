<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The order states the module uses: four of its own and PrestaShop's.
 *
 * Its own (module_name pay_com_payments, unremovable, created at install, ids in PAY_COM_OS_*):
 * - AWAITING "Awaiting Pay.com payment": the order exists, nothing is charged. Not paid, not
 *   logable, no invoice, no email: as PrestaShop's own awaiting states (bank wire, cheque), the stock
 *   is taken when the order is placed and given back if it fails or is cancelled.
 * - AUTHORIZED "Pay.com payment authorized": a hold to capture (manual capture). Logable, so it counts
 *   and can be prepared; not paid, no invoice until captured.
 * - PROCESSING "Awaiting Pay.com funds": a charge whose funds are still clearing (ACH, SEPA). Not paid.
 * - REVIEW "Pay.com payment to review": money arrived that doesn't match the order (amount, currency,
 *   disputed, refunded first, late): nothing is captured or shipped until the merchant accepts or denies.
 */
class OrderStates
{
    public const AWAITING = 'PAY_COM_OS_AWAITING';
    public const AUTHORIZED = 'PAY_COM_OS_AUTHORIZED';
    public const PROCESSING = 'PAY_COM_OS_PROCESSING';
    public const REVIEW = 'PAY_COM_OS_REVIEW';

    /**
     * name, colour, and the flags of PrestaShop's OrderState.
     *
     * @var array<string, array{name: string, color: string, logable: bool, paid: bool, invoice: bool, send_email: bool, template: string}>
     */
    public const DEFINITIONS = [
        self::AWAITING => ['name' => 'Awaiting Pay.com payment', 'color' => '#4169E1', 'logable' => false, 'paid' => false, 'invoice' => false, 'send_email' => false, 'template' => ''],
        self::AUTHORIZED => ['name' => 'Pay.com payment authorized', 'color' => '#1E90FF', 'logable' => true, 'paid' => false, 'invoice' => false, 'send_email' => false, 'template' => ''],
        self::PROCESSING => ['name' => 'Awaiting Pay.com funds', 'color' => '#6A5ACD', 'logable' => false, 'paid' => false, 'invoice' => false, 'send_email' => false, 'template' => ''],
        self::REVIEW => ['name' => 'Pay.com payment to review', 'color' => '#FF8C00', 'logable' => false, 'paid' => false, 'invoice' => false, 'send_email' => false, 'template' => ''],
    ];

    /** @var array<string, int> */
    private $ids;

    /**
     * @param array<string, int>|null $ids for tests; the configuration table otherwise
     */
    public function __construct(?array $ids = null)
    {
        $this->ids = $ids ?? [];
    }

    public function id(string $name): int
    {
        if (!isset($this->ids[$name])) {
            $this->ids[$name] = (int) \Configuration::getGlobalValue($name);
        }

        return $this->ids[$name];
    }

    public function awaiting(): int
    {
        return $this->id(self::AWAITING);
    }

    public function authorized(): int
    {
        return $this->id(self::AUTHORIZED);
    }

    public function processing(): int
    {
        return $this->id(self::PROCESSING);
    }

    public function review(): int
    {
        return $this->id(self::REVIEW);
    }

    public function paid(): int
    {
        return $this->id('PS_OS_PAYMENT');
    }

    public function error(): int
    {
        return $this->id('PS_OS_ERROR');
    }

    public function cancelled(): int
    {
        return $this->id('PS_OS_CANCELED');
    }

    public function refunded(): int
    {
        return $this->id('PS_OS_REFUND');
    }

    public function backorderUnpaid(): int
    {
        return $this->id('PS_OS_OUTOFSTOCK_UNPAID');
    }

    public function backorderPaid(): int
    {
        return $this->id('PS_OS_OUTOFSTOCK_PAID');
    }

    /** @return int[] the module's own states */
    public function own(): array
    {
        return [$this->awaiting(), $this->authorized(), $this->processing(), $this->review()];
    }

    /** An order still waiting for its Pay.com payment (placed on backorder, it says so instead). */
    public function isAwaiting(int $stateId): bool
    {
        return $stateId > 0 && \in_array($stateId, [$this->awaiting(), $this->backorderUnpaid()], true);
    }
}
