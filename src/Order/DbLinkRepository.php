<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * pay_com_order on PrestaShop's Db.
 */
final class DbLinkRepository implements LinkRepository
{
    private const TABLE = 'pay_com_order';

    public function forOrder(int $orderId): PaymentLink
    {
        $link = $this->find($orderId);
        if ($link !== null) {
            return $link;
        }
        $link = new PaymentLink();
        $link->orderId = $orderId;

        return $link;
    }

    public function find(int $orderId): ?PaymentLink
    {
        return $this->one('id_order = ' . (int) $orderId);
    }

    public function save(PaymentLink $link): void
    {
        $now = date('Y-m-d H:i:s');
        $row = [
            'id_order' => (int) $link->orderId,
            'id_cart' => (int) $link->cartId,
            'id_shop' => (int) $link->shopId,
            'id_customer' => (int) $link->customerId,
            'order_reference' => pSQL($link->orderReference),
            'reference' => pSQL($link->reference),
            'session_id' => self::nullable($link->sessionId),
            'return_token_hash' => self::nullable($link->returnTokenHash),
            'customer_reference' => self::nullable($link->customerReference),
            'payment_state' => pSQL($link->paymentState),
            'payment_id' => self::nullable($link->paymentId),
            'review_payment_id' => self::nullable($link->reviewPaymentId),
            'capture_charge_id' => self::nullable($link->captureChargeId),
            'in_progress_since' => self::nullable($link->inProgressSince),
            'voided_payment_ids' => pSQL((string) json_encode(array_values($link->voidedPaymentIds))),
            'accepted_amount' => $link->acceptedAmount === null ? null : (int) $link->acceptedAmount,
            'accepted_currency' => self::nullable($link->acceptedCurrency),
            'environment' => pSQL($link->environment),
            'closed_settled_at' => self::nullable($link->closedSettledAt),
            'date_upd' => $now,
        ];
        // PrestaShop's Db turns '' into NULL with null values on: these columns aren't nullable.
        foreach (['order_reference', 'reference', 'environment'] as $column) {
            if ($row[$column] === '') {
                unset($row[$column]);
            }
        }
        $db = \Db::getInstance();
        if ($link->id === null) {
            $existing = $this->find($link->orderId);
            if ($existing !== null) {
                $link->id = $existing->id;
            }
        }
        if ($link->id === null) {
            $row['date_add'] = $now;
            $db->insert(self::TABLE, $row, true);
            $link->id = (int) $db->Insert_ID();
            $link->dateAdd = $now;

            return;
        }
        $db->update(self::TABLE, $row, 'id_pay_com_order = ' . (int) $link->id, 0, true);
    }

    public function findBySession(string $sessionId): ?PaymentLink
    {
        return $sessionId === '' ? null : $this->one('session_id = \'' . pSQL($sessionId) . '\'');
    }

    public function findByReference(string $reference): ?PaymentLink
    {
        return $reference === '' ? null : $this->one('reference = \'' . pSQL($reference) . '\'');
    }

    public function findByReturnToken(string $token): ?PaymentLink
    {
        return $token === '' ? null : $this->one('return_token_hash = \'' . pSQL(hash('sha256', $token)) . '\'');
    }

    public function findByPayment(string $paymentId): ?PaymentLink
    {
        if ($paymentId === '') {
            return null;
        }
        $id = pSQL($paymentId);

        return $this->one('payment_id = \'' . $id . '\' OR capture_charge_id = \'' . $id . '\'');
    }

    public function touch(PaymentLink $link): void
    {
        \Db::getInstance()->update(self::TABLE, ['date_upd' => date('Y-m-d H:i:s')], 'id_pay_com_order = ' . (int) $link->id);
    }

    public function reconcileCandidates(int $pendingDays, int $fundsDays, int $authorizedDays, int $checkedBefore, int $limit): array
    {
        $since = static function (int $days): string {
            return '\'' . date('Y-m-d H:i:s', time() - $days * 86400) . '\'';
        };
        $recent = '(date_add >= ' . $since($pendingDays) . ' OR in_progress_since >= ' . $since($fundsDays) . ')';
        // Cancelled orders stop once their session is settled.
        $where = 'date_upd < \'' . date('Y-m-d H:i:s', $checkedBefore) . '\' AND ('
            . '(payment_state = \'pending\' AND ' . $recent . ')'
            . ' OR (payment_state = \'processing\' AND date_add >= ' . $since($fundsDays) . ')'
            . ' OR (payment_state = \'authorized\' AND date_add >= ' . $since($authorizedDays) . ')'
            . ' OR (payment_state IN (\'failed\', \'cancelled\') AND closed_settled_at IS NULL AND ' . $recent . ')'
            . ')';
        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . $where . ' ORDER BY date_upd ASC, id_pay_com_order ASC LIMIT ' . max(1, $limit),
            true,
            false
        );

        return array_map([self::class, 'hydrate'], \is_array($rows) ? $rows : []);
    }

    private function one(string $where): ?PaymentLink
    {
        $row = \Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . $where . ' ORDER BY id_pay_com_order DESC', false);

        return \is_array($row) && $row !== [] ? self::hydrate($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): PaymentLink
    {
        $text = static function ($value): ?string {
            return $value === null || $value === '' ? null : (string) $value;
        };
        $link = new PaymentLink();
        $link->id = (int) $row['id_pay_com_order'];
        $link->orderId = (int) $row['id_order'];
        $link->cartId = (int) $row['id_cart'];
        $link->shopId = (int) $row['id_shop'];
        $link->customerId = (int) $row['id_customer'];
        $link->orderReference = (string) $row['order_reference'];
        $link->reference = (string) $row['reference'];
        $link->sessionId = $text($row['session_id']);
        $link->returnTokenHash = $text($row['return_token_hash']);
        $link->customerReference = $text($row['customer_reference']);
        $link->paymentState = (string) $row['payment_state'];
        $link->paymentId = $text($row['payment_id']);
        $link->reviewPaymentId = $text($row['review_payment_id'] ?? null);
        $link->captureChargeId = $text($row['capture_charge_id']);
        $link->inProgressSince = $text($row['in_progress_since'] ?? null);
        $voided = json_decode((string) ($row['voided_payment_ids'] ?? '[]'), true);
        $link->voidedPaymentIds = \is_array($voided) ? array_values(array_map('strval', $voided)) : [];
        $link->acceptedAmount = $row['accepted_amount'] === null ? null : (int) $row['accepted_amount'];
        $link->acceptedCurrency = $text($row['accepted_currency']);
        $link->environment = (string) $row['environment'];
        $link->closedSettledAt = $text($row['closed_settled_at']);
        $link->dateAdd = $text($row['date_add']);

        return $link;
    }

    /**
     * @return string|null
     */
    private static function nullable(?string $value)
    {
        return $value === null || $value === '' ? null : pSQL($value);
    }
}
