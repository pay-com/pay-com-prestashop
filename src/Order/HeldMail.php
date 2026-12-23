<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Holds back the order confirmation email PrestaShop's validateOrder() sends when the module creates
 * an order that isn't paid yet, and sends it, exactly as PrestaShop built it, once the payment
 * holds money (paid, authorized, funds pending). A failed or cancelled order never sends it.
 *
 * actionEmailSendBefore lets a module stop an email; while the module places an order (hold()), the
 * order_conf emails of that order are kept in pay_com_held_mail instead.
 */
class HeldMail
{
    private const TABLE = 'pay_com_held_mail';
    private const TEMPLATES = ['order_conf'];

    /** @var bool */
    private static $holding = false;

    /**
     * Runs $fn (validateOrder()) with its confirmation emails held back.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function hold(callable $fn)
    {
        $previous = self::$holding;
        self::$holding = true;
        try {
            return $fn();
        } finally {
            self::$holding = $previous;
        }
    }

    /**
     * The hook: false stops the email.
     *
     * @param array<string, mixed> $params actionEmailSendBefore's
     */
    public function intercept(array $params): bool
    {
        if (!self::$holding || !\in_array((string) ($params['template'] ?? ''), self::TEMPLATES, true)) {
            return true;
        }
        $vars = \is_array($params['templateVars'] ?? null) ? $params['templateVars'] : [];
        $orderId = (int) ($vars['{id_order}'] ?? 0);
        if ($orderId <= 0) {
            return true;
        }
        $payload = [
            'idLang' => (int) ($params['idLang'] ?? 0),
            'template' => (string) $params['template'],
            'subject' => (string) ($params['subject'] ?? ''),
            'templateVars' => $vars,
            'to' => $params['to'] ?? null,
            'toName' => $params['toName'] ?? null,
            'from' => $params['from'] ?? null,
            'fromName' => $params['fromName'] ?? null,
            'templatePath' => (string) ($params['templatePath'] ?? _PS_MAIL_DIR_),
            'idShop' => $params['idShop'] ?? null,
            'bcc' => $params['bcc'] ?? null,
            'replyTo' => $params['replyTo'] ?? null,
        ];
        \Db::getInstance()->insert(self::TABLE, [
            'id_order' => $orderId,
            'payload' => pSQL((string) json_encode($payload), true),
            'date_add' => date('Y-m-d H:i:s'),
        ]);

        return false;
    }

    /** Sends the order's held emails and forgets them. */
    public function release(int $orderId): void
    {
        $db = \Db::getInstance();
        $rows = $db->executeS('SELECT id_pay_com_held_mail, payload FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_order = ' . (int) $orderId);
        foreach (\is_array($rows) ? $rows : [] as $row) {
            // Taken first: two finalizers at once never send it twice.
            if (!$db->delete(self::TABLE, 'id_pay_com_held_mail = ' . (int) $row['id_pay_com_held_mail']) || $db->Affected_Rows() < 1) {
                continue;
            }
            $mail = json_decode((string) $row['payload'], true);
            if (!\is_array($mail)) {
                continue;
            }
            \Mail::send(
                (int) $mail['idLang'],
                (string) $mail['template'],
                (string) $mail['subject'],
                (array) $mail['templateVars'],
                $mail['to'],
                $mail['toName'],
                $mail['from'],
                $mail['fromName'],
                null,
                null,
                (string) $mail['templatePath'],
                false,
                $mail['idShop'] === null ? null : (int) $mail['idShop'],
                $mail['bcc'],
                $mail['replyTo']
            );
        }
    }

    public function discard(int $orderId): void
    {
        \Db::getInstance()->delete(self::TABLE, 'id_order = ' . (int) $orderId);
    }
}
