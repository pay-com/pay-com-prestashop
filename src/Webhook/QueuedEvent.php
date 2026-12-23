<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Webhook;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** A row of pay_com_webhook_event: only the event's ids, never its body. */
final class QueuedEvent
{
    public const QUEUED = 'queued';
    public const DONE = 'done';
    public const DROPPED = 'dropped';

    /** Events that mean a payment completed: an unknown order for one of these is logged as an error. */
    private const PAYMENTS = ['payment_session.completed', 'charge.succeeded', 'hold.requires_capture', 'hold.succeeded', 'hold.captured'];

    private const FAILURES = ['payment_session.failed', 'charge.failed', 'hold.failed', 'hold.canceled'];

    /** @var int */
    public $id;

    /** @var string */
    public $eventId;

    /** @var string */
    public $type;

    /** @var string|null */
    public $sessionId;

    /** @var string|null */
    public $reference;

    /** @var string|null */
    public $orderId;

    /** @var int */
    public $shopId;

    /** @var int */
    public $attempts;

    /** @var string */
    public $status;

    public function __construct(int $id, string $eventId, string $type, ?string $sessionId, ?string $reference, ?string $orderId, int $shopId, int $attempts, string $status)
    {
        $this->id = $id;
        $this->eventId = $eventId;
        $this->type = $type;
        $this->sessionId = $sessionId;
        $this->reference = $reference;
        $this->orderId = $orderId;
        $this->shopId = $shopId;
        $this->attempts = $attempts;
        $this->status = $status;
    }

    public function isPayment(): bool
    {
        return \in_array($this->type, self::PAYMENTS, true);
    }

    public function isFailure(): bool
    {
        return \in_array($this->type, self::FAILURES, true);
    }
}
