<?php

/**
 * POST module/pay_com_payments/cron with the cron token in the X-Pay-Com-Cron-Token header (or the POST
 * field "token"): the webhook queue and the reconciler (src/Cron/Cron). Never takes the token from
 * the URL.
 */

use PayCom\PrestaShop\Front\MachineController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsCronModuleFrontController extends MachineController
{
    protected function answer(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(405, ['error' => 'POST only, with the token in the X-Pay-Com-Cron-Token header.']);

            return;
        }
        $cron = $this->module->services()->cron();
        $sent = (string) ($_SERVER['HTTP_X_PAY_COM_CRON_TOKEN'] ?? ($_POST['token'] ?? ''));
        if (!$cron->validToken($sent)) {
            $this->json(403, ['error' => 'invalid token']);

            return;
        }
        $this->json(200, $cron->run(isset($_POST['reconcile'])));
    }
}
