<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Front;

use PayCom\PrestaShop\Checkout\OrderCannotBePaid;
use PayCom\PrestaShop\Checkout\TooManySessions;
use PayCom\PrestaShop\Support\NotConfigured;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The storefront's JSON endpoints: POST only, behind the visitor's CSRF token, with PrestaShop's
 * front controller set up (shop, language, customer, cart) and nothing rendered.
 *
 * PrestaShop's init() lets go of a cart that was ordered; the cart the visitor's cookie named
 * before that is kept here ($cookieCartId), so Place order pressed again on the same page pays
 * the order that cart became.
 */
abstract class JsonController extends \ModuleFrontController
{
    /** @var \Pay_com_payments */
    public $module;

    /** @var bool */
    public $ssl = true;

    /** @var int */
    protected $cookieCartId = 0;

    public function init(): void
    {
        $this->cookieCartId = (int) \PayCom\PrestaShop\Support\CookieValue::get($this->context->cookie, 'id_cart');
        parent::init();
    }

    public function run(): void
    {
        $this->init();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && !$this->allowsGet()) {
            $this->respond(405, ['error' => 'POST only.']);

            return;
        }
        if (!$this->allowsGet() && !Csrf::valid($this->context->cookie)) {
            $this->respond(403, ['error' => 'Your session expired. Please reload the page.']);

            return;
        }
        try {
            [$status, $payload] = $this->handle();
        } catch (OrderCannotBePaid|TooManySessions $e) {
            [$status, $payload] = [$e instanceof TooManySessions ? 429 : 409, ['error' => $this->translated($e->getMessage())]];
        } catch (NotConfigured $e) {
            [$status, $payload] = [503, ['error' => 'Pay.com is not available right now.']];
        } catch (\Exception $e) {
            $this->module->services()->logger()->error('Pay.com storefront request failed', [
                'controller' => static::class,
                'error' => \get_class($e),
                'message' => \PayCom\PrestaShop\Vendor\Commerce\Support\Redact::text(\Tools::substr($e->getMessage(), 0, 300)),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            [$status, $payload] = [500, ['error' => 'Something went wrong. Please try again.']];
        }
        $this->respond($status, $payload);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    abstract protected function handle(): array;

    protected function allowsGet(): bool
    {
        return false;
    }

    /** PrestaShop lists the texts to translate from their literal l() calls. */
    private function translated(string $message): string
    {
        switch ($message) {
            case OrderCannotBePaid::IN_PROGRESS:
                return $this->module->l('Your payment is still being processed. You don\'t need to pay again; we\'ll confirm your order when it clears.', 'jsoncontroller');
            case OrderCannotBePaid::NO_ANSWER:
                return $this->module->l('Pay.com didn\'t answer. Please try again in a moment.', 'jsoncontroller');
            default:
                return $this->module->l($message, 'jsoncontroller');
        }
    }

    /** The posted JSON body, or the form fields. */
    protected function input(string $name): string
    {
        $value = $this->body()[$name] ?? \Tools::getValue($name, '');

        return \is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * An object of the posted JSON body ([] when absent).
     *
     * @return array<string, mixed>
     */
    protected function inputArray(string $name): array
    {
        $value = $this->body()[$name] ?? null;

        return \is_array($value) ? $value : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        static $json = null;
        if ($json === null) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            $json = \is_array($decoded) ? $decoded : [];
        }

        return $json;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function respond(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
}
