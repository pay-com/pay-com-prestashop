<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\NotConfigured;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What the Finalizer's decision doesn't say about an order's payment, read from Pay.com.
 */
class PaymentReader
{
    /** @var ClientFactory */
    private $clients;

    /** @var Logger */
    private $logger;

    public function __construct(ClientFactory $clients, Logger $logger)
    {
        $this->clients = $clients;
        $this->logger = $logger;
    }

    /**
     * The charge the order's hold was captured as: refunds go through it. A hold captured in Pay.com's
     * dashboard is known only from the hold itself. Null when it isn't captured or can't be read.
     */
    public function captureOf(PaymentLink $link): ?string
    {
        $holdId = (string) $link->paymentId;
        if (strpos($holdId, 'hld_') !== 0) {
            return null;
        }
        try {
            return self::captured($this->clients->forLink($link)->getHold($holdId))[0];
        } catch (ApiException|TransportException|NotConfigured $e) {
            $this->logger->warning('Could not read a captured Pay.com hold', ['order_id' => $link->orderId, 'error' => \get_class($e)]);

            return null;
        }
    }

    /** Whether the order's session ended without anyone trying to pay on it: its time ran out. */
    public function ranOutOfTime(PaymentLink $link): bool
    {
        if (!$link->hasSession()) {
            return false;
        }
        try {
            return $this->clients->forLink($link)->getPaymentSession((string) $link->sessionId)->expiredUnused();
        } catch (ApiException|TransportException|NotConfigured $e) {
            return false;
        }
    }

    /**
     * What a hold was captured as.
     *
     * @param array<string, mixed> $hold as the API returns it
     *
     * @return array{0: string|null, 1: int|null} the first charge, and all that was captured in minor units
     */
    public static function captured(array $hold): array
    {
        $charges = isset($hold['charges']['data']) && \is_array($hold['charges']['data']) ? $hold['charges']['data'] : [];
        $id = null;
        $amount = null;
        foreach ($charges as $charge) {
            if (\is_array($charge) && strpos((string) ($charge['id'] ?? ''), 'chrg_') === 0
                && \in_array($charge['status'] ?? 'succeeded', ['succeeded', 'pending'], true)
            ) {
                $id = $id ?? (string) $charge['id'];
                $amount = isset($charge['amount']) ? (int) $amount + (int) $charge['amount'] : $amount;
            }
        }

        return [$id, $amount];
    }
}
