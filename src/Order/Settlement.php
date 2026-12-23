<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Finalizer\Finalizer;
use PayCom\PrestaShop\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\PrestaShop\Vendor\Commerce\Model\PaymentSession;
use PayCom\PrestaShop\Vendor\Commerce\Support\Lock;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Support\ClientFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The one way an order is finalized: commerce-core's Finalizer with the client of the shop and
 * environment the order's session was made in, under the order's lock. The return URL, the webhook,
 * the reconciler, the cleanup guard and the admin's actions all come here.
 */
class Settlement
{
    /** @var ClientFactory */
    private $clients;

    /** @var PsOrderGateway */
    private $orders;

    /** @var OrderBackend */
    private $backend;

    /** @var LinkRepository */
    private $links;

    /** @var Lock */
    private $lock;

    /** @var Logger */
    private $logger;

    public function __construct(ClientFactory $clients, PsOrderGateway $orders, OrderBackend $backend, LinkRepository $links, Lock $lock, Logger $logger)
    {
        $this->clients = $clients;
        $this->orders = $orders;
        $this->backend = $backend;
        $this->links = $links;
        $this->lock = $lock;
        $this->logger = $logger;
    }

    /**
     * @param string $trigger return_url, webhook, reconciler, cleanup, attach, admin
     * @param string|null $sessionId the session a webhook is about, which may be one the order had before
     */
    public function settle(int $orderId, string $trigger, ?string $sessionId = null): FinalizeResult
    {
        $order = $this->backend->load($orderId);
        if ($order === null) {
            throw new \RuntimeException('Order not found.');
        }
        $link = $this->links->find($orderId);
        $client = $this->clients->forEnvironment($link !== null ? $link->environment : '', Scope::shop($order->shopId, $order->shopGroupId));

        return (new Finalizer($client, $this->orders, $this->lock, $this->logger))->finalize($this->orders->snapshot($orderId), $trigger, $sessionId);
    }

    /**
     * Whether a payment on the order's session is waiting for its funds: a bank payment reads "open"
     * for days, and must not be paid a second time meanwhile. Noted on the order the first time.
     *
     * @throws ApiException|TransportException when Pay.com can't say
     */
    public function inProgress(PaymentLink $link): bool
    {
        if (!$link->hasSession()) {
            return false;
        }
        $client = $this->clients->forLink($link);
        try {
            $session = $client->getPaymentSession((string) $link->sessionId);
            // Completed, but its charge isn't shown yet: paid as far as the shopper is concerned.
            $settling = $session->status === PaymentSession::STATUS_COMPLETED && $session->paymentId() === null && !$session->hasFailed();
            $inProgress = $settling || $client->isPaymentInProgress($session);
        } catch (ApiException $e) {
            if ($e->httpStatus() !== 404) {
                throw $e;
            }
            // The session is gone, and any payment on it.
            $inProgress = false;
        }
        $inProgress ? $this->noteInProgress($link) : $this->clearInProgress($link);

        return $inProgress;
    }

    /** Records when the order's payment was first seen in progress, with one note for the merchant. */
    public function noteInProgress(PaymentLink $link): void
    {
        $this->locked($link->orderId, function () use ($link): void {
            // Read again: another request may have settled the order since.
            $fresh = $this->links->forOrder($link->orderId);
            if ($fresh->inProgressSince === null && !$fresh->holdsPayment()) {
                $fresh->inProgressSince = date('Y-m-d H:i:s');
                $this->links->save($fresh);
                $this->backend->addNote($fresh->orderId, $fresh->paymentState === PaymentLink::STATE_CANCELLED
                    ? 'A payment for this cancelled order is still being processed. If it goes through, it is refunded automatically.'
                    : 'A payment for this order is still being processed: a bank payment can take days. The order moves on by itself once it is decided. Do not ship yet.');
            }
            $link->inProgressSince = $fresh->inProgressSince;
        });
    }

    private function clearInProgress(PaymentLink $link): void
    {
        if ($link->inProgressSince === null) {
            return;
        }
        $this->locked($link->orderId, function () use ($link): void {
            $fresh = $this->links->forOrder($link->orderId);
            $fresh->inProgressSince = null;
            $this->links->save($fresh);
            $link->inProgressSince = null;
        });
    }

    /**
     * Runs $fn under the order's finalize lock (the admin's Accept, Deny and capture).
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public function locked(int $orderId, callable $fn)
    {
        return $this->lock->synchronized('pay-com-finalize-' . $orderId, 10, $fn);
    }

    public function gateway(): PsOrderGateway
    {
        return $this->orders;
    }
}
