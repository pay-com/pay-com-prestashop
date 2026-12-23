<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cron;

use PayCom\PrestaShop\Vendor\Commerce\Finalizer\Outcome;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\OrderBackend;
use PayCom\PrestaShop\Order\OrderStates;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\SessionBlocker;
use PayCom\PrestaShop\Order\Settlement;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The safety net for orders whose shopper never came back and whose webhook never arrived: unpaid
 * orders of the last 2 days, those whose payment waits for its funds of the last 14 (bank payments
 * take days), authorized ones of the last 8 (an expired hold cancels its order), and cancelled or
 * failed ones whose session paid after all (refunded, or reopened). A cancelled order whose session
 * is still open gets it blocked; each is checked until its session is seen settled.
 *
 * Every run goes through all of them, the one checked longest ago first, for at most four minutes:
 * the next run goes on where it stopped.
 *
 * PrestaShop has no cleanup of unpaid orders of its own: an order still unpaid after a day, whose
 * session can be blocked (no payment in progress), is cancelled here (its stock goes back).
 */
class Reconciler
{
    public const PENDING_DAYS = 2;
    public const FUNDS_DAYS = 14;
    public const AUTHORIZED_DAYS = 8;
    public const UNPAID_CANCEL_AFTER = 86400;
    private const BATCH = 50;
    private const RUN_SECONDS = 240;

    /** @var LinkRepository */
    private $links;

    /** @var Settlement */
    private $settlement;

    /** @var SessionBlocker */
    private $blocker;

    /** @var OrderBackend */
    private $orders;

    /** @var OrderStates */
    private $states;

    /** @var Logger */
    private $logger;

    /** @var callable(): int */
    private $now;

    public function __construct(
        LinkRepository $links,
        Settlement $settlement,
        SessionBlocker $blocker,
        OrderBackend $orders,
        OrderStates $states,
        Logger $logger,
        ?callable $now = null,
    ) {
        $this->links = $links;
        $this->settlement = $settlement;
        $this->blocker = $blocker;
        $this->orders = $orders;
        $this->states = $states;
        $this->logger = $logger;
        $this->now = $now ?? 'time';
    }

    /**
     * @return array<string, int> how many orders ended how
     */
    public function run(): array
    {
        $counts = [];
        $started = ($this->now)();
        do {
            $links = $this->links->reconcileCandidates(self::PENDING_DAYS, self::FUNDS_DAYS, self::AUTHORIZED_DAYS, $started, self::BATCH);
            foreach ($links as $link) {
                try {
                    $outcome = $this->reconcile($link);
                } catch (\Exception $e) {
                    $this->logger->warning('Pay.com reconcile failed for an order', ['order_id' => $link->orderId, 'error' => \get_class($e)]);
                    $outcome = 'error';
                }
                // Checked now: neither this run nor the start of the next one comes back to it.
                $this->links->touch($link);
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            }
        } while (\count($links) === self::BATCH && ($this->now)() - $started < self::RUN_SECONDS);

        return $counts;
    }

    public function reconcile(PaymentLink $link): string
    {
        $closed = \in_array($link->paymentState, [PaymentLink::STATE_FAILED, PaymentLink::STATE_CANCELLED], true);
        $result = $this->settlement->settle($link->orderId, 'reconciler');
        $fresh = $this->links->forOrder($link->orderId);
        if ($closed) {
            if ($result->outcome === Outcome::PENDING) {
                // Cancelled while its session is still open: nobody may pay it now.
                $blocked = $this->blocker->block($fresh);
                if ($blocked === SessionBlocker::IN_FLIGHT) {
                    $this->settlement->noteInProgress($fresh);
                }
                if ($blocked !== SessionBlocker::BLOCKED && $blocked !== SessionBlocker::PROCESSED) {
                    return 'cancelled_open';
                }
            }
            if ($result->outcome !== Outcome::PENDING || !$fresh->hasSession()) {
                $fresh->closedSettledAt = date('Y-m-d H:i:s', ($this->now)());
                $this->links->save($fresh);
            }

            return 'cancelled_' . $result->outcome;
        }
        if (\in_array($result->outcome, [Outcome::PENDING, Outcome::NO_SESSION], true) && $fresh->paymentState === PaymentLink::STATE_PENDING
            && $this->unpaidFor($link) >= self::UNPAID_CANCEL_AFTER
        ) {
            return $this->cancelUnpaid($fresh);
        }

        return $result->outcome;
    }

    /** Not paid within a day: blocked first, then cancelled. One with a payment in progress stays. */
    private function cancelUnpaid(PaymentLink $link): string
    {
        $blocked = $this->blocker->block($link);
        if ($blocked === SessionBlocker::PROCESSED) {
            // It completed or failed meanwhile: settle that instead.
            $this->settlement->settle($link->orderId, 'cleanup');

            return 'cleanup_settled';
        }
        if ($blocked === SessionBlocker::IN_FLIGHT) {
            $this->settlement->noteInProgress($link);

            return 'cleanup_in_progress';
        }
        if ($blocked !== SessionBlocker::BLOCKED) {
            return 'cleanup_kept';
        }
        $order = $this->orders->load($link->orderId);
        if ($order === null) {
            return 'cleanup_missing';
        }
        $cancelled = false;
        foreach ($this->orders->group($order) as $member) {
            if ($this->states->isAwaiting($member->stateId) || $member->stateId === $this->states->error()) {
                $this->orders->changeState($member->id, $this->states->cancelled());
                $cancelled = true;
            }
        }
        $link->paymentState = PaymentLink::STATE_CANCELLED;
        $link->closedSettledAt = date('Y-m-d H:i:s', ($this->now)());
        $this->links->save($link);
        $this->orders->addNote($link->orderId, $cancelled
            ? 'Not paid within a day: the payment was stopped and the order cancelled.'
            : 'Not paid within a day: the payment was stopped. The order was moved on by hand, so its state was left as it is.');
        $this->logger->info('Cancelled an unpaid Pay.com order', ['order_id' => $link->orderId]);

        return 'cleanup_cancelled';
    }

    private function unpaidFor(PaymentLink $link): int
    {
        $placed = $link->dateAdd !== null ? strtotime($link->dateAdd) : false;

        return $placed === false ? 0 : ($this->now)() - $placed;
    }
}
