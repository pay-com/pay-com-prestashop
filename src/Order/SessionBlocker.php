<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\PaymentActions;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Support\ClientFactory;
use PayCom\PrestaShop\Support\NotConfigured;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Blocks an unpaid order's session before the order is cancelled or gets another session, so the
 * shopper can't pay it any more; cancels an authorized order's hold.
 */
class SessionBlocker
{
    /** Nothing can be paid on it any more: blocked now, or it failed, expired or is gone. */
    public const BLOCKED = 'blocked';
    /** A payment is going through (a bank payment can take days): keep the order. */
    public const IN_FLIGHT = 'in_flight';
    /** The session took a payment already: finalize it instead. */
    public const PROCESSED = 'processed';
    /** Pay.com didn't say: the session may still be paid. */
    public const UNREACHABLE = 'unreachable';

    /** @var ClientFactory */
    private $clients;

    /** @var Logger */
    private $logger;

    public function __construct(ClientFactory $clients, Logger $logger)
    {
        $this->clients = $clients;
        $this->logger = $logger;
    }

    public function block(PaymentLink $link): string
    {
        if (!$link->hasSession()) {
            return self::BLOCKED;
        }
        try {
            switch ($this->clients->forLink($link)->releasePaymentSession((string) $link->sessionId)) {
                case SessionRelease::IN_PROGRESS:
                    return self::IN_FLIGHT;
                case SessionRelease::COMPLETED:
                    return self::PROCESSED;
                default:
                    return self::BLOCKED;
            }
        } catch (ApiException $e) {
            $this->logger->warning('Could not block a Pay.com session', ['order_id' => $link->orderId, 'error' => $e->errorCode() ?? $e->httpStatus()]);
        } catch (TransportException|NotConfigured $e) {
            $this->logger->warning('Could not block a Pay.com session', ['order_id' => $link->orderId, 'error' => \get_class($e)]);
            if ($e instanceof NotConfigured && $link->dateAdd !== null && strtotime($link->dateAdd) < time() - SessionLifetime::MINUTES * 60) {
                // The shop has no key any more for where it was made, but it expired: nobody can pay it.
                return self::BLOCKED;
            }
        }

        return self::UNREACHABLE;
    }

    /** Cancels the order's hold (never twice: the idempotency key is the hold's). */
    public function cancelHold(PaymentLink $link): bool
    {
        $holdId = (string) $link->paymentId;
        if (strpos($holdId, 'hld_') !== 0) {
            return false;
        }
        try {
            (new PaymentActions($this->clients->forLink($link)))->cancel($holdId, 'cancel-' . $holdId);

            return true;
        } catch (ApiException|TransportException|NotConfigured $e) {
            $this->logger->warning('Could not cancel a Pay.com hold', [
                'order_id' => $link->orderId,
                'error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : \get_class($e),
            ]);

            return false;
        }
    }
}
