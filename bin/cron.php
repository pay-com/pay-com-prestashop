<?php

/**
 * The module's cron from the command line, for a crontab on the shop's server:
 *
 *     * * * * * php /path/to/prestashop/modules/pay_com_payments/bin/cron.php
 *
 * No token: only someone on the server can run it.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 3) . '/config/config.inc.php';

$module = Module::getInstanceByName('pay_com_payments');
if (!$module instanceof Pay_com_payments || !$module->active) {
    fwrite(STDERR, "The Pay.com module is not enabled.\n");
    exit(1);
}
PayCom\PrestaShop\Support\Kernel::bootForCli();
echo json_encode($module->services()->cron()->run(in_array('--reconcile', (array) ($_SERVER['argv'] ?? []), true))), "\n";
