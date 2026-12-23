<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Webhook;

use PayCom\PrestaShop\Vendor\Commerce\Webhook\Event;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class DbEventQueue implements EventQueue
{
    private const TABLE = 'pay_com_webhook_event';

    public function receive(Event $event, int $shopId, int $delaySeconds, string $status = QueuedEvent::QUEUED): ?QueuedEvent
    {
        $row = [
            'event_id' => pSQL($event->id),
            'type' => pSQL($event->type),
            'session_id' => self::nullable($event->paymentSessionId()),
            'reference' => self::nullable($event->reference()),
            'order_id' => self::nullable($event->orderId()),
            'charge_id' => self::nullable($event->chargeId()),
            'id_shop' => $shopId,
            'attempts' => 0,
            'status' => pSQL($status),
            'process_after' => date('Y-m-d H:i:s', time() + $delaySeconds),
            'date_add' => date('Y-m-d H:i:s'),
        ];
        $db = \Db::getInstance();
        // The event id is unique: a redelivery inserts nothing.
        $db->insert(self::TABLE, $row, true, true, \Db::INSERT_IGNORE);
        if ($db->Affected_Rows() < 1) {
            return null;
        }

        return $this->find($event->id);
    }

    public function find(string $eventId): ?QueuedEvent
    {
        $row = \Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE event_id = \'' . pSQL($eventId) . '\'');

        return \is_array($row) && $row !== [] && hash_equals((string) $row['event_id'], $eventId) ? self::hydrate($row) : null;
    }

    public function due(int $limit): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE status = \'' . QueuedEvent::QUEUED . '\''
            . ' AND process_after <= \'' . date('Y-m-d H:i:s') . '\' ORDER BY process_after ASC LIMIT ' . max(1, $limit)
        );

        return array_map([self::class, 'hydrate'], \is_array($rows) ? $rows : []);
    }

    public function done(QueuedEvent $event): void
    {
        $this->update($event, ['status' => QueuedEvent::DONE, 'attempts' => $event->attempts + 1]);
    }

    public function retryLater(QueuedEvent $event): bool
    {
        $wait = self::RETRY_MINUTES[$event->attempts] ?? null;
        if ($wait === null) {
            $this->update($event, ['status' => QueuedEvent::DROPPED, 'attempts' => $event->attempts + 1]);

            return false;
        }
        $this->update($event, ['attempts' => $event->attempts + 1, 'process_after' => date('Y-m-d H:i:s', time() + $wait * 60)]);

        return true;
    }

    public function purge(): int
    {
        $db = \Db::getInstance();
        $db->delete(self::TABLE, 'date_add < \'' . date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400) . '\'');

        return (int) $db->Affected_Rows();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function update(QueuedEvent $event, array $fields): void
    {
        \Db::getInstance()->update(self::TABLE, $fields, 'id_pay_com_webhook_event = ' . (int) $event->id);
        $event->attempts = (int) ($fields['attempts'] ?? $event->attempts);
        $event->status = (string) ($fields['status'] ?? $event->status);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): QueuedEvent
    {
        $text = static function ($value): ?string {
            return $value === null || $value === '' ? null : (string) $value;
        };

        return new QueuedEvent(
            (int) $row['id_pay_com_webhook_event'],
            (string) $row['event_id'],
            (string) $row['type'],
            $text($row['session_id']),
            $text($row['reference']),
            $text($row['order_id']),
            (int) $row['id_shop'],
            (int) $row['attempts'],
            (string) $row['status']
        );
    }

    /**
     * @return string|null
     */
    private static function nullable(?string $value)
    {
        return $value === null || $value === '' ? null : pSQL($value);
    }
}
