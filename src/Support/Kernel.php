<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What PrestaShop's order code needs around it outside a storefront or back office page (the
 * command-line cron, the webhook and cron endpoints, which skip the storefront's set-up): a Symfony
 * container (emails find their locale through it), the context's current locale and a currency.
 */
final class Kernel
{
    /** Boots PrestaShop's back office kernel for the command line, once. */
    public static function bootForCli(): void
    {
        global $kernel;
        if (isset($kernel) && $kernel instanceof \Symfony\Component\HttpKernel\KernelInterface) {
            return;
        }
        require_once _PS_ROOT_DIR_ . '/app/AppKernel.php';
        $class = 'AppKernel';
        if (is_file(_PS_ROOT_DIR_ . '/app/AdminKernel.php')) {
            // PrestaShop 9: one kernel per application; the command line uses the back office's.
            require_once _PS_ROOT_DIR_ . '/app/AdminKernel.php';
            $class = 'AdminKernel';
        }
        $kernel = new $class('prod', false);
        $kernel->boot();
        self::context($kernel->getContainer());
    }

    /**
     * The context's locale and currency, from a container.
     *
     * @param object|null $container a Symfony or PrestaShop legacy container
     */
    public static function context($container): void
    {
        $context = \Context::getContext();
        if (!$context->language instanceof \Language || !$context->language->id) {
            $context->language = new \Language((int) \Configuration::get('PS_LANG_DEFAULT'));
        }
        if (!$context->currency instanceof \Currency || !$context->currency->id) {
            $context->currency = \Currency::getDefaultCurrency();
        }
        if ($context->getCurrentLocale() === null && $container !== null && method_exists($container, 'get')) {
            try {
                $context->currentLocale = $container->get('prestashop.core.localization.locale.repository')
                    ->getLocale($context->language->getLocale());
            } catch (\Exception $e) {
                // Emails then find it through the container themselves.
            }
        }
    }
}
