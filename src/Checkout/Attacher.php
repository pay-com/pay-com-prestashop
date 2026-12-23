<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Api\ApiException;
use PayCom\PrestaShop\Vendor\Commerce\Api\TransportException;
use PayCom\PrestaShop\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\PrestaShop\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\PrestaShop\Vendor\Commerce\Finalizer\Outcome;
use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Order\CartRestores;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\OrderBackend;
use PayCom\PrestaShop\Order\OrderStates;
use PayCom\PrestaShop\Order\OrderView;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\SessionBlocker;
use PayCom\PrestaShop\Order\Settlement;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Ties the session the shopper's page shows to the order PrestaShop just placed, before the browser
 * pays (README, "Flow", step 3):
 *
 * - only an order still waiting for its payment; one that already holds a payment shows as paid;
 * - an earlier session of the same order (paid in another tab) is stopped or settled first;
 * - the unpaid orders the cart was given back from have their session stopped and are cancelled;
 *   one paid after all makes this order the duplicate (cancelled, the paid one shown);
 * - a session the API refuses to PATCH (processed, expired), or about to expire, is never charged:
 *   the order gets a new one and the page shows it.
 *
 * Nothing takes a session's place while a payment on it may still go through (a bank payment can
 * take days), or while Pay.com doesn't say: the shopper would pay twice.
 */
class Attacher
{
    /** @var SessionService */
    private $sessions;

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

    /** @var CartRestores */
    private $restores;

    /** @var callable(OrderView): string */
    private $confirmationUrl;

    /** @var SavedSource|null */
    private $cards;

    /** @var Logger */
    private $logger;

    public function __construct(
        SessionService $sessions,
        LinkRepository $links,
        Settlement $settlement,
        SessionBlocker $blocker,
        OrderBackend $orders,
        OrderStates $states,
        CartRestores $restores,
        callable $confirmationUrl,
        Logger $logger,
        ?SavedSource $cards = null,
    ) {
        $this->sessions = $sessions;
        $this->links = $links;
        $this->settlement = $settlement;
        $this->blocker = $blocker;
        $this->orders = $orders;
        $this->states = $states;
        $this->restores = $restores;
        $this->confirmationUrl = $confirmationUrl;
        $this->logger = $logger;
        $this->cards = $cards;
    }

    /**
     * @return array<string, mixed> ready (orderId, returnUrl, source), paid (redirect) or remount (a new session)
     *
     * @throws OrderCannotBePaid with a message for the shopper
     */
    public function attach(
        OrderView $order,
        string $shownSessionId,
        string $slot,
        string $owner,
        string $customerReference,
        bool $registered,
        string $savedCard = '',
    ): array {
        $link = $this->links->forOrder($order->id);
        if (!$this->payable($order, $link)) {
            if ($link->holdsPayment() || $link->paymentState === PaymentLink::STATE_REVIEW) {
                return $this->paid($order, $slot, $owner);
            }
            throw new OrderCannotBePaid('This order can no longer be paid. Please place your order again.');
        }
        $link = $this->sessions->linkOrder($order, $customerReference);
        $source = $this->savedSource($order, $savedCard);
        $stored = $this->sessions->stored($slot, $owner);
        $shown = $stored !== null && hash_equals($stored->sessionId, $shownSessionId) && $this->sessions->usable($stored, $order);

        // The order has another session already (paid in another tab, say), or one too old to pay.
        if ($link->hasSession() && (!$shown || $link->sessionId !== $stored->sessionId)) {
            if ($this->paidMeanwhile($link)) {
                return $this->paid($order, $slot, $owner);
            }
            $this->sessions->forgetSession((string) $link->sessionId);
        }
        $duplicate = $this->settlePreviousOrders($order, $stored, $slot, $owner);
        if ($duplicate !== null) {
            return $duplicate;
        }
        if ($stored === null || !$shown) {
            return $this->remount($order, $slot, $owner, $customerReference, $registered);
        }
        try {
            $this->sessions->tieToOrder($order, $stored, $slot, $owner);
        } catch (TransportException $e) {
            throw new OrderCannotBePaid(OrderCannotBePaid::NO_ANSWER);
        } catch (ApiException $e) {
            $this->logger->info('Pay.com session could not take the order', [
                'order_id' => $order->id,
                'error' => $e->errorCode() ?? $e->httpStatus(),
            ]);
            // A session that took a payment for this order already (paid, then Place order again) is
            // the payment; a spent one (declined, expired) is just replaced, the order still unpaid.
            if ($link->sessionId === $stored->sessionId) {
                if ($this->paidMeanwhile($link)) {
                    return $this->paid($order, $slot, $owner);
                }
            } elseif ($this->sessions->release($stored, SessionService::scope($order)) === SessionRelease::IN_PROGRESS) {
                throw new OrderCannotBePaid(OrderCannotBePaid::IN_PROGRESS);
            }
            // A stopped session still takes the order, but declines every payment: never shown again.
            $this->sessions->forget($slot, $owner);

            return $this->remount($order, $slot, $owner, $customerReference, $registered);
        }

        return array_filter([
            'ready' => true,
            'orderId' => (string) $order->id,
            'returnUrl' => $this->sessions->returnUrl($stored->returnToken, $order->shopId),
            'source' => $source,
        ], static function ($value): bool {
            return $value !== null;
        });
    }

    /** Still waiting for its payment: awaiting, or a payment error the shopper pays again. */
    private function payable(OrderView $order, PaymentLink $link): bool
    {
        if ($this->states->isAwaiting($order->stateId)) {
            return true;
        }

        return $order->stateId === $this->states->error() && $link->paymentState === PaymentLink::STATE_PENDING;
    }

    private function savedSource(OrderView $order, string $publicId): ?string
    {
        if ($publicId === '' || $this->cards === null) {
            return null;
        }
        $source = $this->cards->sourceFor($publicId, $order);
        if ($source === null) {
            throw new OrderCannotBePaid('This saved card can no longer be used. Please choose another payment method.');
        }

        return $source;
    }

    /**
     * @return array<string, mixed>
     */
    private function remount(OrderView $order, string $slot, string $owner, string $customerReference, bool $registered): array
    {
        $created = $this->sessions->createForOrder($order, $slot, $owner, $customerReference, $registered);

        return [
            'remount' => true,
            'orderId' => (string) $order->id,
            'sessionId' => $created['session_id'],
            'clientSecret' => $created['client_secret'],
            'total' => $created['total'],
            'saveCard' => $created['save_card'],
            'message' => 'Please check your payment details and pay again.',
        ];
    }

    /**
     * Stops the order's session, so another one can take its place; whether it was paid instead.
     *
     * @throws OrderCannotBePaid while a payment on it may still go through, or Pay.com doesn't say
     */
    private function paidMeanwhile(PaymentLink $link): bool
    {
        switch ($this->blocker->block($link)) {
            case SessionBlocker::BLOCKED:
                return false;
            case SessionBlocker::UNREACHABLE:
                throw new OrderCannotBePaid(OrderCannotBePaid::NO_ANSWER);
            case SessionBlocker::PROCESSED:
                try {
                    $result = $this->settlement->settle($link->orderId, 'attach');
                } catch (ApiException|TransportException|LockNotAcquired $e) {
                    throw new OrderCannotBePaid(OrderCannotBePaid::NO_ANSWER);
                }
                if ($result->outcome !== Outcome::PENDING) {
                    return self::holdsPayment($result);
                }
        }
        try {
            $this->settlement->noteInProgress($link);
        } catch (LockNotAcquired $e) {
            // Being settled right now: noted when it is next seen in progress.
        }
        throw new OrderCannotBePaid(OrderCannotBePaid::IN_PROGRESS);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function settlePreviousOrders(OrderView $order, ?StoredSession $stored, string $slot, string $owner): ?array
    {
        foreach ($this->restores->origins($order->cartId) as $previousId) {
            if ($previousId === $order->id) {
                continue;
            }
            $previous = $this->orders->load($previousId);
            $link = $this->links->find($previousId);
            // One cancelled or refunded since is over: what it took was given back.
            if ($previous === null || $link === null || $previous->module !== 'pay_com_payments'
                || $link->paymentState === PaymentLink::STATE_CANCELLED
                || \in_array($previous->stateId, [$this->states->cancelled(), $this->states->refunded()], true)
            ) {
                continue;
            }
            $shared = $stored !== null && $link->sessionId === $stored->sessionId;
            if ($link->holdsPayment() || $link->paymentState === PaymentLink::STATE_REVIEW || (!$shared && $this->paidMeanwhile($link))) {
                return $this->duplicate($order, $previousId, $slot, $owner);
            }
            $previous = $this->orders->load($previousId);
            if ($previous === null || !$this->payable($previous, $this->links->forOrder($previousId))) {
                continue;
            }
            $this->cancel($previousId, sprintf('Replaced by order %s, placed again from the same cart.', $order->reference));
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function duplicate(OrderView $order, int $paidId, string $slot, string $owner): array
    {
        $paid = $this->orders->load($paidId);
        $this->cancel($order->id, sprintf('Cancelled: order %s from the same cart was already paid.', $paid !== null ? $paid->reference : (string) $paidId));
        $this->logger->warning('Cancelled a duplicate order; the cart was already paid', ['order_id' => $order->id, 'paid_order_id' => $paidId]);

        return $this->paid($paid ?? $order, $slot, $owner);
    }

    private function cancel(int $orderId, string $note): void
    {
        $order = $this->orders->load($orderId);
        if ($order === null) {
            return;
        }
        $link = $this->links->forOrder($orderId);
        foreach ($this->orders->group($order) as $member) {
            if ($this->payable($member, $link)) {
                $this->orders->changeState($member->id, $this->states->cancelled());
            }
        }
        $link->paymentState = PaymentLink::STATE_CANCELLED;
        $this->links->save($link);
        $this->orders->addNote($orderId, $note);
    }

    /**
     * @return array<string, mixed>
     */
    private function paid(OrderView $order, string $slot, string $owner): array
    {
        $this->sessions->forget($slot, $owner);

        return [
            'paid' => true,
            'redirect' => ($this->confirmationUrl)($order),
            'orderReference' => $order->reference,
        ];
    }

    private static function holdsPayment(FinalizeResult $result): bool
    {
        return $result->isSuccessful() || $result->outcome === Outcome::NEEDS_REVIEW;
    }
}
