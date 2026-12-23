<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Support;

use PayCom\PrestaShop\Vendor\Commerce\Api\CurlTransport;
use PayCom\PrestaShop\Vendor\Commerce\Api\HttpResponse;
use PayCom\PrestaShop\Vendor\Commerce\Api\HttpTransport;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The module's HTTP transport: commerce-core's cURL transport (PrestaShop requires ext-curl), behind the
 * hook actionPayDotComApiRequest. A module hooked there may answer a request instead of the network,
 * for tests; nothing in this module registers it, and a shop without such a module sends every request
 * out.
 *
 * The hook gets the request's headers without the key (headersWithoutKey()): base64 of a key is the
 * key, and PrestaShop's debug profiler keeps hooks' arguments.
 */
final class Transport implements HttpTransport
{
    /** PrestaShop lowers hook names, which is why this one says PayDotCom (README.md). */
    public const HOOK = 'actionPayDotComApiRequest';

    private const HIDDEN = 'redacted';

    /** @var HttpTransport */
    private $inner;

    /** @var bool */
    private $hooks;

    public function __construct(?HttpTransport $inner = null, bool $hooks = true)
    {
        $this->inner = $inner ?? new CurlTransport();
        $this->hooks = $hooks;
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        if ($this->hooks && class_exists('Hook') && \Hook::getIdByName(self::HOOK)) {
            // Never the key: a hooked module gets what it needs to answer, nothing to call Pay.com with.
            $answers = \Hook::exec(self::HOOK, [
                'method' => $method,
                'url' => $url,
                'headers' => self::headersWithoutKey($headers),
                'body' => $body,
            ], null, true);
            foreach (\is_array($answers) ? $answers : [] as $answer) {
                if ($answer instanceof HttpResponse) {
                    return $answer;
                }
            }
        }

        return $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
    }

    /**
     * The headers in lower case, without any header named as an API key. Of the authorization only
     * Basic's shape is left (whether it has a username and a password), so whoever
     * answers in Pay.com's place can check that the request is sent as Pay.com's docs say.
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    public static function headersWithoutKey(array $headers): array
    {
        $shown = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            if (substr(str_replace(['-', '_'], '', $name), -6) === 'apikey') {
                continue;
            }
            $shown[$name] = $name === 'authorization' ? self::shapeOf($value) : $value;
        }

        return $shown;
    }

    private static function shapeOf(string $authorization): string
    {
        if (preg_match('/^Basic (\S+)$/', $authorization, $match) !== 1) {
            return self::HIDDEN;
        }
        $parts = explode(':', (string) base64_decode($match[1], true), 2);
        if (\count($parts) !== 2) {
            return self::HIDDEN;
        }
        $hide = static function (string $part): string {
            return $part === '' ? '' : self::HIDDEN;
        };

        return 'Basic ' . base64_encode($hide($parts[0]) . ':' . $hide($parts[1]));
    }
}
