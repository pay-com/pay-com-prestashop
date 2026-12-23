<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cron;

use PayCom\PrestaShop\Vendor\Commerce\Support\Lock;
use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Checkout\AccountMethods;
use PayCom\PrestaShop\Config\Encryptor;
use PayCom\PrestaShop\Order\SlipRefunds;
use PayCom\PrestaShop\Webhook\EventQueue;
use PayCom\PrestaShop\Webhook\WebhookHandler;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The module's scheduled work: webhook events whose time has come (failure events after ten
 * minutes, early ones with backoff), the purge of events older than three days, the reconciler and
 * the refunds Pay.com hasn't decided or answered (every 15 minutes) and, once a day, the Pay.com
 * account's payment methods of every key (AccountMethods). One run at a time.
 *
 * It runs from (any of) POST module/pay_com_payments/cron with the cron token in the X-Pay-Com-Cron-Token
 * header or the POST body, never the URL; PrestaShop's cronjobs module (actionCronJob); the
 * command line (bin/cron.php); or, without any of those, at most every five minutes after a
 * storefront request was answered.
 */
class Cron
{
    public const LAST_RUN = 'PAY_COM_CRON_LAST_RUN';
    public const LAST_RECONCILE = 'PAY_COM_CRON_LAST_RECONCILE';
    public const TOKEN = 'PAY_COM_CRON_TOKEN';
    private const RECONCILE_EVERY = 900;
    private const FALLBACK_EVERY = 300;
    private const EVENTS_PER_RUN = 50;

    /** @var EventQueue */
    private $queue;

    /** @var WebhookHandler */
    private $webhooks;

    /** @var Reconciler */
    private $reconciler;

    /** @var Lock */
    private $lock;

    /** @var Encryptor */
    private $encryptor;

    /** @var Logger */
    private $logger;

    /** @var AccountMethods */
    private $methods;

    /** @var SlipRefunds */
    private $refunds;

    public function __construct(
        EventQueue $queue,
        WebhookHandler $webhooks,
        Reconciler $reconciler,
        Lock $lock,
        Encryptor $encryptor,
        Logger $logger,
        AccountMethods $methods,
        SlipRefunds $refunds,
    ) {
        $this->queue = $queue;
        $this->webhooks = $webhooks;
        $this->reconciler = $reconciler;
        $this->lock = $lock;
        $this->encryptor = $encryptor;
        $this->logger = $logger;
        $this->methods = $methods;
        $this->refunds = $refunds;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(bool $forceReconcile = false): array
    {
        try {
            return $this->lock->synchronized('pay-com-cron', 0, function () use ($forceReconcile): array {
                \Configuration::updateGlobalValue(self::LAST_RUN, (string) time());
                $events = 0;
                foreach ($this->queue->due(self::EVENTS_PER_RUN) as $event) {
                    $this->webhooks->process($event);
                    ++$events;
                }
                $purged = $this->queue->purge();
                $reconciled = null;
                $refunds = null;
                $last = (int) \Configuration::getGlobalValue(self::LAST_RECONCILE);
                if ($forceReconcile || $last + self::RECONCILE_EVERY <= time()) {
                    \Configuration::updateGlobalValue(self::LAST_RECONCILE, (string) time());
                    $refunds = $this->refunds->followUp();
                    $reconciled = $this->reconciler->run();
                }
                try {
                    $methods = $this->methods->refreshDaily();
                } catch (\Exception $e) {
                    // Never in the way of webhooks and the reconciler: tomorrow's run tries again.
                    $this->logger->warning('Could not read the Pay.com account\'s payment methods', ['error' => \get_class($e)]);
                    $methods = 0;
                }

                return ['events' => $events, 'purged' => $purged, 'reconciled' => $reconciled, 'refunds' => $refunds, 'account_methods' => $methods];
            });
        } catch (LockNotAcquired $e) {
            return ['skipped' => 'another run is going'];
        }
    }

    public function validToken(string $sent): bool
    {
        $token = $this->token();

        return $token !== '' && $sent !== '' && hash_equals($token, $sent);
    }

    public function token(): string
    {
        $stored = (string) \Configuration::getGlobalValue(self::TOKEN);

        return $stored === '' ? '' : $this->encryptor->decrypt($stored);
    }

    /** Without a cron: after a storefront request was answered, at most every five minutes. */
    public function fallbackDue(): bool
    {
        return (int) \Configuration::getGlobalValue(self::LAST_RUN) + self::FALLBACK_EVERY <= time();
    }

    /**
     * @return array{last_run: int|null, late: bool, token: string, url: string, cli: string}
     */
    public function status(): array
    {
        $last = (int) \Configuration::getGlobalValue(self::LAST_RUN);

        return [
            'last_run' => $last > 0 ? $last : null,
            'late' => $last > 0 && $last < time() - 1800,
            'token' => $this->token(),
            'url' => \Context::getContext()->link->getModuleLink('pay_com_payments', 'cron', [], true),
            'cli' => _PS_MODULE_DIR_ . 'pay_com_payments/bin/cron.php',
        ];
    }

    public function logger(): Logger
    {
        return $this->logger;
    }
}
