<?php

/**
 * GET /.well-known/apple-developer-merchantid-domain-association (the module's route): Apple Pay's
 * domain association file (see DomainAssociation). Plain text, cached by browsers for an hour.
 */

use PayCom\PrestaShop\Config\Scope;
use PayCom\PrestaShop\Front\MachineController;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pay_com_paymentsApplepayModuleFrontController extends MachineController
{
    protected function answer(): void
    {
        $shop = $this->context->shop;
        $content = $this->module->active
            ? $this->module->services()->applePayAssociation()->content(Scope::shop((int) $shop->id, (int) $shop->id_shop_group), (string) $shop->domain_ssl)
            : '';
        header_remove('Cache-Control');
        if ($content === '') {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');

            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo $content;
    }
}
