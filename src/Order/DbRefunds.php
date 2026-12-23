<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @phpstan-import-type Refund from Refunds
 */
final class DbRefunds implements Refunds
{
    private const TABLE = 'pay_com_refund';

    public function find(string $refundId): ?array
    {
        return $refundId === '' ? null : ($this->select('refund_id = \'' . pSQL($refundId) . '\'')[0] ?? null);
    }

    public function remember(string $refundId, int $orderId, int $slipId, int $amount, string $currency, string $chargeId = '', string $status = self::DONE): void
    {
        $db = \Db::getInstance();
        $db->insert(self::TABLE, [
            'refund_id' => pSQL($refundId),
            'id_order' => $orderId,
            'id_order_slip' => $slipId,
            'charge_id' => pSQL($chargeId),
            'status' => pSQL($status),
            'amount' => $amount,
            'currency' => pSQL($currency),
            'date_add' => date('Y-m-d H:i:s'),
        ], false, true, \Db::INSERT_IGNORE);
        if ($slipId > 0) {
            $db->update(self::TABLE, ['id_order_slip' => $slipId], 'refund_id = \'' . pSQL($refundId) . '\' AND id_order_slip = 0');
        }
    }

    public function setStatus(string $refundId, string $status): void
    {
        \Db::getInstance()->update(self::TABLE, ['status' => pSQL($status)], 'refund_id = \'' . pSQL($refundId) . '\'');
    }

    public function forget(string $refundId): void
    {
        \Db::getInstance()->delete(self::TABLE, 'refund_id = \'' . pSQL($refundId) . '\'');
    }

    public function forSlip(int $slipId): ?string
    {
        return $slipId <= 0 ? null : ($this->select('id_order_slip = ' . $slipId)[0]['refund_id'] ?? null);
    }

    public function linkSlip(string $refundId, int $slipId): void
    {
        \Db::getInstance()->update(self::TABLE, ['id_order_slip' => $slipId], 'refund_id = \'' . pSQL($refundId) . '\'');
    }

    public function withoutSlip(int $orderId, int $amount, string $currency): ?string
    {
        $found = $this->select('id_order = ' . $orderId . ' AND id_order_slip = 0 AND amount = ' . $amount . ' AND currency = \'' . pSQL($currency) . '\''
            . ' AND status IN (\'\', \'' . self::DONE . '\', \'' . self::PENDING . '\')');

        return $found[0]['refund_id'] ?? null;
    }

    public function failedOf(string $chargeId, int $amount, string $currency): ?array
    {
        return $chargeId === '' ? null : ($this->select('charge_id = \'' . pSQL($chargeId) . '\' AND amount = ' . $amount
            . ' AND currency = \'' . pSQL($currency) . '\' AND status IN (\'' . self::FAILED . '\', \'' . self::UNKNOWN . '\')')[0] ?? null);
    }

    public function toCheck(array $orderIds): array
    {
        return $orderIds === [] ? [] : $this->select('id_order IN (' . implode(', ', array_map('intval', $orderIds)) . ')'
            . ' AND status IN (\'' . self::FAILED . '\', \'' . self::UNKNOWN . '\')');
    }

    public function open(int $days): array
    {
        return $this->select('status IN (\'' . self::PENDING . '\', \'' . self::UNANSWERED . '\')'
            . ' AND date_add >= \'' . date('Y-m-d H:i:s', time() - $days * 86400) . '\'');
    }

    /**
     * @return Refund[] oldest first
     */
    private function select(string $where): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . $where . ' ORDER BY date_add ASC, refund_id ASC LIMIT 200',
            true,
            false
        );

        return array_map(static function (array $row): array {
            return [
                'refund_id' => (string) $row['refund_id'],
                'order_id' => (int) $row['id_order'],
                'slip_id' => (int) $row['id_order_slip'],
                'charge_id' => (string) $row['charge_id'],
                // Kept by a version before 1.0.0, which knew only refunds that were made.
                'status' => (string) $row['status'] !== '' ? (string) $row['status'] : self::DONE,
                'amount' => (int) $row['amount'],
                'currency' => (string) $row['currency'],
                'date_add' => (string) $row['date_add'],
            ];
        }, \is_array($rows) ? $rows : []);
    }
}
