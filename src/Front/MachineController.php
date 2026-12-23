<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Front;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Endpoints called by machines, not shoppers (the webhook, the cron, Apple's domain check): none of
 * the storefront's set-up (cookie, cart, maintenance page, redirects) runs, only the shop PrestaShop
 * resolved from the request's address.
 */
abstract class MachineController extends \ModuleFrontController
{
    /** @var \Pay_com_payments */
    public $module;

    public function run(): void
    {
        // What PrestaShop's order code needs (emails, invoices), without the storefront's set-up.
        $this->context->controller = $this;
        if ($this->getContainer() === null) {
            $this->container = $this->buildContainer();
        }
        \PayCom\PrestaShop\Support\Kernel::context($this->getContainer());
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');
        $this->answer();
    }

    abstract protected function answer(): void;

    /**
     * @param array<string, mixed> $payload
     */
    protected function json(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
}
