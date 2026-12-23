<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Checkout;

use PayCom\PrestaShop\Vendor\Commerce\Finalizer\Outcome;
use PayCom\PrestaShop\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Order\LinkRepository;
use PayCom\PrestaShop\Order\PaymentLink;
use PayCom\PrestaShop\Order\Settlement;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The return URL (README, "Flow", step 4): the one-time token finds the order, the Finalizer reads
 * the payment from Pay.com, and the shopper goes to the order confirmation (it holds a payment, or
 * one is waiting for its funds: a bank payment can take days), or back to the checkout with a copy
 * of their cart (not paid, failed). Query parameters other than the token mean nothing; a repeated
 * return finalizes again, which changes nothing once settled.
 */
class ReturnHandler
{
    public const CONFIRMATION = 'confirmation';
    public const CHECKOUT = 'checkout';
    public const CART = 'cart';

    /** @var LinkRepository */
    private $links;

    /** @var Settlement */
    private $settlement;

    /** @var Logger */
    private $logger;

    public function __construct(LinkRepository $links, Settlement $settlement, Logger $logger)
    {
        $this->links = $links;
        $this->settlement = $settlement;
        $this->logger = $logger;
    }

    /**
     * @return array{0: string, 1: int, 2: string} where to go, the order id, and a message for the shopper
     */
    public function handle(string $token): array
    {
        $link = preg_match('/^[0-9a-f]{40}$/', $token) ? $this->links->findByReturnToken($token) : null;
        if ($link === null) {
            return [self::CART, 0, 'We could not find this payment. If you paid, your order confirmation will follow by email.'];
        }
        $inProgress = false;
        try {
            $result = $this->settlement->settle($link->orderId, 'return_url');
            $outcome = $result->outcome;
            $inProgress = $outcome === Outcome::PENDING && $this->settlement->inProgress($link);
        } catch (LockNotAcquired $e) {
            $outcome = Outcome::PENDING;
        } catch (\Exception $e) {
            $this->logger->warning('Pay.com return could not finalize', ['order_id' => $link->orderId, 'error' => \get_class($e)]);
            $outcome = Outcome::PENDING;
        }
        $link = $this->links->forOrder($link->orderId);
        if ($inProgress || $link->holdsPayment() || $link->paymentState === PaymentLink::STATE_REVIEW) {
            return [self::CONFIRMATION, $link->orderId, ''];
        }
        switch ($outcome) {
            case Outcome::PENDING:
            case Outcome::NO_SESSION:
                return [
                    self::CHECKOUT,
                    $link->orderId,
                    'We haven\'t received your payment yet. If you just paid, don\'t pay again: we\'ll confirm your order by email. Otherwise, please try again.',
                ];
            case Outcome::FAILED:
                return [self::CHECKOUT, $link->orderId, 'Your payment did not go through. Please try again or choose another payment method.'];
            default:
                return [self::CART, $link->orderId, 'This order can no longer be paid. Please place it again.'];
        }
    }
}
