<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Controller\Admin;

use PrestaShopBundle\Controller\Admin\FrameworkBundleAdminController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The Pay.com block's buttons on the order page: capture, void, accept, deny, check again. POST
 * only, with the employee's order permission and the block's token for this order.
 */
class OrderController extends FrameworkBundleAdminController
{
    public function actionAction(Request $request, int $orderId, string $action): RedirectResponse
    {
        $module = \Module::getInstanceByName('pay_com_payments');
        if (!$module instanceof \Pay_com_payments || !$this->isGranted('update', 'AdminOrders')
            || !hash_equals(self::token($orderId), (string) $request->request->get('pay_com_token', ''))
        ) {
            $this->addFlash('error', 'You can\'t do this, or the page expired. Please try again.');

            return $this->redirectToRoute('admin_orders_view', ['orderId' => $orderId]);
        }
        $notice = $module->services()->orderActions()->run($action, $orderId);
        $this->addFlash($notice['type'] === 'info' ? 'success' : $notice['type'], $notice['message']);

        return $this->redirectToRoute('admin_orders_view', ['orderId' => $orderId]);
    }

    /** The block's token: this employee, this order. */
    public static function token(int $orderId): string
    {
        $employee = \Context::getContext()->employee;

        return hash_hmac('sha256', 'pay_com_order|' . ($employee instanceof \Employee ? (int) $employee->id : 0) . '|' . $orderId, _COOKIE_KEY_);
    }
}
