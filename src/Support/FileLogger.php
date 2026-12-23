<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Writes the module's log to var/logs/pay_com_payments-<date>.log, outside the web root's reach (PrestaShop's
 * var/ answers 403). Always wrapped in commerce-core's RedactingLogger (Services::logger()), so card
 * data, pm_… ids, client secrets, keys, emails and IP addresses never reach it. Info lines only
 * with the debug setting; warnings and errors always.
 */
final class FileLogger implements Logger
{
    /** @var string */
    private $directory;

    /** @var bool */
    private $debug;

    public function __construct(string $directory, bool $debug)
    {
        $this->directory = rtrim($directory, '/');
        $this->debug = $debug;
    }

    public function info(string $message, array $context = []): void
    {
        if ($this->debug) {
            $this->write('INFO', $message, $context);
        }
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            return;
        }
        $line = sprintf(
            "[%s] %s %s%s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            $level,
            str_replace(["\r", "\n"], ' ', $message),
            $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)
        );
        @file_put_contents($this->directory . '/pay_com_payments-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
