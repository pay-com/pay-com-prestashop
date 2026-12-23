<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Webhook;

use PayCom\PrestaShop\Vendor\Commerce\Webhook\Event;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Verified webhook events, kept once each (by event id) for three days, so a redelivery does
 * nothing twice; the ones to process later wait here (failure events ten minutes, events whose order
 * isn't found yet with backoff).
 */
interface EventQueue
{
    /** Minutes to wait before each retry; then the event is dropped. */
    public const RETRY_MINUTES = [1, 5, 15, 30, 60, 120];

    public const KEEP_DAYS = 3;

    /** The new row, or null when the event was received before. */
    public function receive(Event $event, int $shopId, int $delaySeconds, string $status = QueuedEvent::QUEUED): ?QueuedEvent;

    public function find(string $eventId): ?QueuedEvent;

    /** @return QueuedEvent[] queued events whose time has come, oldest first */
    public function due(int $limit): array;

    public function done(QueuedEvent $event): void;

    /** Waits for the next retry; false when the retries are over (the event is dropped). */
    public function retryLater(QueuedEvent $event): bool;

    /** Forgets events older than KEEP_DAYS. */
    public function purge(): int;
}
