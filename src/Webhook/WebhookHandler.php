<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Webhook;

use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Webhook\Event;
use PayCom\PrestaShop\Vendor\Commerce\Webhook\InvalidSignature;
use PayCom\PrestaShop\Vendor\Commerce\Webhook\SignatureVerifier;
use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Config\Settings;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\Settlement;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * POST module/pay_com_payments/webhook. The signature is the authentication (no CSRF token): the shop's
 * current and previous secrets verify it. Each event is kept once (EventQueue) and is only ever a
 * reason to finalize the order again from Pay.com's API, never a source of amounts or states.
 *
 * Payment events are processed at once; failure events wait ten minutes (so they can't undo an order
 * whose retry succeeded) and events whose order isn't found yet are retried by the cron; refund
 * events are noted on their order by charge, then the order is finalized again.
 */
class WebhookHandler
{
    public const FAILURE_DELAY = 600;

    /** @var Settings */
    private $settings;

    /** @var LinkRepository */
    private $links;

    /** @var Settlement */
    private $settlement;

    /** @var EventQueue */
    private $queue;

    /** @var RefundNotes */
    private $refunds;

    /** @var Logger */
    private $logger;

    public function __construct(Settings $settings, LinkRepository $links, Settlement $settlement, EventQueue $queue, RefundNotes $refunds, Logger $logger)
    {
        $this->settings = $settings;
        $this->links = $links;
        $this->settlement = $settlement;
        $this->queue = $queue;
        $this->refunds = $refunds;
        $this->logger = $logger;
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(Scope $scope, string $signature, string $body): array
    {
        $secrets = $this->secrets($scope);
        if ($secrets === []) {
            return [500, ['error' => 'webhook secret not configured']];
        }
        try {
            (new SignatureVerifier($secrets))->verify($signature, $body);
            $event = Event::fromJson($body);
        } catch (InvalidSignature|\UnexpectedValueException $e) {
            $this->logger->warning('Rejected Pay.com webhook', ['error' => $e->getMessage()]);

            return [400, ['error' => 'invalid signature']];
        }
        if ($event->affectsRefunds()) {
            return $this->refund($event, (int) $scope->shopId);
        }
        if (!$event->affectsOrderPayment()) {
            return [200, ['received' => true]];
        }
        $queued = $this->queue->receive($event, (int) $scope->shopId, $event->isFailure() ? self::FAILURE_DELAY : 0);
        if ($queued === null) {
            $known = $this->queue->find($event->id);
            if ($known === null || $known->status !== QueuedEvent::QUEUED || $event->isFailure()) {
                return [200, ['received' => true, 'duplicate' => true]];
            }
            // Pay.com sent it again while it waits for a retry: try now.
            $queued = $known;
        }
        if ($event->isFailure()) {
            return [200, ['received' => true, 'deferred' => true]];
        }

        return $this->process($queued);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function process(QueuedEvent $event): array
    {
        $link = $this->findLink($event);
        if ($link === null) {
            $retried = $this->queue->retryLater($event);
            $context = ['event_id' => $event->eventId, 'type' => $event->type];
            if ($retried) {
                $this->logger->info('Pay.com webhook for an order not found yet; will retry', $context);
            } elseif ($event->isPayment()) {
                // A completed payment the shop can't tie to an order: loud, once the retries are over.
                $this->logger->error('Pay.com webhook for an unknown order', $context);
            } else {
                $this->logger->info('Pay.com webhook for an unknown order', $context);
            }

            return [200, $retried ? ['received' => true, 'queued' => true] : ['received' => true]];
        }
        try {
            $result = $this->settlement->settle($link->orderId, 'webhook', $event->sessionId);
        } catch (LockNotAcquired $e) {
            $this->queue->retryLater($event);

            return [200, ['received' => true, 'queued' => true]];
        } catch (\Exception $e) {
            $this->logger->error('Pay.com webhook finalize failed', ['event_id' => $event->eventId, 'error' => \get_class($e)]);
            $this->queue->retryLater($event);

            return [503, ['error' => 'retry']];
        }
        $this->queue->done($event);

        return [200, ['received' => true, 'outcome' => $result->outcome]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function refund(Event $event, int $shopId): array
    {
        if ($this->queue->find($event->id) !== null) {
            return [200, ['received' => true, 'duplicate' => true]];
        }
        try {
            $orderId = $this->refunds->record($event);
        } catch (\Exception $e) {
            $this->logger->error('Pay.com refund webhook failed', ['event_id' => $event->id, 'error' => \get_class($e)]);

            return [503, ['error' => 'retry']];
        }
        $this->queue->receive($event, $shopId, 0, QueuedEvent::DONE);
        if ($orderId === null) {
            return [200, ['received' => true]];
        }
        try {
            $result = $this->settlement->settle($orderId, 'webhook');
        } catch (\Exception $e) {
            // The refund is noted; the next finalize looks at the charge again.
            $this->logger->warning('Pay.com finalize after a refund failed', ['event_id' => $event->id, 'error' => \get_class($e)]);

            return [200, ['received' => true]];
        }

        return [200, ['received' => true, 'outcome' => $result->outcome]];
    }

    private function findLink(QueuedEvent $event): ?PaymentLink
    {
        $link = $this->links->findBySession((string) $event->sessionId) ?? $this->links->findByReference((string) $event->reference);
        if ($link === null && $event->orderId !== null && ctype_digit($event->orderId)) {
            $link = $this->links->find((int) $event->orderId);
        }

        return $link !== null && $link->hasSession() ? $link : null;
    }

    /**
     * Every secret this shop's endpoints may sign with: both environments' (an event of the other
     * one is found or not by its session like any other), current and replaced.
     *
     * @return string[]
     */
    private function secrets(Scope $scope): array
    {
        $credentials = $this->settings->credentials();
        $secrets = [];
        foreach ([\PayCom\PrestaShop\Vendor\Commerce\Api\Environment::SANDBOX, \PayCom\PrestaShop\Vendor\Commerce\Api\Environment::LIVE] as $environment) {
            foreach ($credentials->webhookSecrets($environment, $scope) as $secret) {
                $secrets[] = $secret;
            }
        }

        return array_values(array_unique($secrets));
    }
}
