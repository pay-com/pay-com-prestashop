<?php

/**
 * POST module/pay_com_payments/webhook: Pay.com's signed events (src/Webhook/WebhookHandler). The signature is
 * the authentication; nothing in the body is trusted beyond which order to finalize again.
 */

use PayCom\PrestaShop\Front\MachineController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsWebhookModuleFrontController extends MachineController
{
    protected function answer(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(405, ['error' => 'POST only.']);

            return;
        }
        $body = (string) file_get_contents('php://input');
        [$status, $payload] = $this->module->services()->webhooks()->handle(
            $this->module->scope($this->context),
            (string) ($_SERVER['HTTP_PAY_SIGNATURE'] ?? ''),
            $body
        );
        $this->json($status, $payload);
    }
}
