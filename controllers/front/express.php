<?php

/**
 * POST module/pay_com_payments/express: the express buttons (product page, cart page, add-to-cart modal).
 * action=start gives the session and the sheet's first totals, quote prices the sheet's address and
 * shipping option, order makes the order from the approved sheet (see ExpressCheckout). A 409 with
 * restart asks the page to start the buttons again.
 */

use PayCom\PrestaShop\Express\ExpressRestart;
use PayCom\PrestaShop\Front\JsonController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsExpressModuleFrontController extends JsonController
{
    protected function handle(): array
    {
        $express = $this->module->services()->express();
        $placement = $this->input('placement');
        try {
            switch ($this->input('action')) {
                case 'start':
                    return [200, $express->start($this->context, $placement, $this->inputArray('product'))];
                case 'quote':
                    return [200, $express->quote($this->context, $placement, $this->inputArray('address'), $this->input('shippingOptionId'))];
                case 'order':
                    return [200, $express->placeOrder($this->context, $placement, $this->input('session_id'), $this->inputArray('payer'), $this->input('shippingOptionId'))];
                default:
                    return [400, ['error' => 'Unknown action.']];
            }
        } catch (ExpressRestart $e) {
            return [409, ['error' => $e->getMessage(), 'restart' => true]];
        }
    }
}
