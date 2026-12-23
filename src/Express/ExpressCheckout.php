<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Express;

use PayCom\PrestaShop\Vendor\Commerce\Support\Logger;
use PayCom\PrestaShop\Vendor\Commerce\Support\Money;
use PayCom\PrestaShop\Checkout\OrderCannotBePaid;
use PayCom\PrestaShop\Checkout\Placement;
use PayCom\PrestaShop\Checkout\SessionService;
use PayCom\PrestaShop\Checkout\SessionStore;
use PayCom\PrestaShop\Support\CookieValue;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Express checkout (Apple Pay and Google Pay buttons outside the payment step), order first like
 * the checkout: the buttons' session is the cart's; once the buyer approves the sheet, the order is
 * made with validateOrder() in "Awaiting Pay.com payment" from what the sheet collected, and the
 * session is PATCHed to its exact total before the SDK pays.
 *
 * The product page buys the product on a cart of its own (in the visitor's cookie, apart from their
 * cart, which stays as it is). The cart page, the add-to-cart modal and the top of the checkout page
 * buy the visitor's cart, on the cart's session: on the checkout page, the payment form below pays
 * the same session, and commerce-checkout keeps the two sides' payments apart. A
 * quote prices the cart at the sheet's (partial) address through PrestaShop's own carriers and
 * taxes, on a hidden address of the visitor's; the visitor's cart gets its addresses back after.
 */
class ExpressCheckout
{
    private const COOKIE_CART = 'pay_com_express_cart';
    private const COOKIE_ADDRESS = 'pay_com_express_address';

    /** @var \Pay_com_payments */
    private $module;

    /** @var SessionService */
    private $sessions;

    /** @var Placement */
    private $placement;

    /** @var Availability */
    private $availability;

    /** @var Payer */
    private $payers;

    /** @var Logger */
    private $logger;

    public function __construct(\Pay_com_payments $module, SessionService $sessions, Placement $placement, Availability $availability, Payer $payers, Logger $logger)
    {
        $this->module = $module;
        $this->sessions = $sessions;
        $this->placement = $placement;
        $this->availability = $availability;
        $this->payers = $payers;
        $this->logger = $logger;
    }

    /**
     * The session the buttons pay on, the sheet's first totals and what it asks for.
     *
     * @param array<string, mixed> $product id_product, qty, group (attribute ids by group), on the product page
     *
     * @return array<string, mixed>
     */
    public function start(\Context $context, string $placement, array $product): array
    {
        $this->assertAvailable($placement, $context);
        $cart = $placement === Availability::PRODUCT ? $this->productCart($context, $product) : $this->visitorCart($context);
        if (!$this->module->isUsableForCart($cart)) {
            throw new OrderCannotBePaid('Pay.com is not available for this cart.');
        }
        $priced = $this->price($context, $cart, $placement, null, '');
        if ($priced['minor'] <= 0) {
            throw new OrderCannotBePaid('There is nothing to pay.');
        }
        [$slot, $owner] = self::slot($placement, $cart);
        $shown = $this->sessions->forCart($this->module->cartContext($cart, $context), $slot, $owner);

        return [
            'sessionId' => $shown['session_id'],
            'clientSecret' => $shown['client_secret'],
            'quote' => $priced['quote'],
            'request' => ['shipping' => !$cart->isVirtualCart(), 'email' => true, 'phone' => $this->availability->asksPhone()],
        ];
    }

    /**
     * The sheet's totals and shipping options at its address, with the chosen option.
     *
     * @param array<string, mixed> $address
     *
     * @return array<string, mixed>
     */
    public function quote(\Context $context, string $placement, array $address, string $shippingOption): array
    {
        $this->assertAvailable($placement, $context);
        $cart = $placement === Availability::PRODUCT ? $this->productCart($context, null) : $this->visitorCart($context);
        $location = null;
        if ($address !== []) {
            $location = $this->payers->location($address);
            if ($location === null) {
                throw new OrderCannotBePaid('We don\'t ship to this address.');
            }
        }

        return $this->price($context, $cart, $placement, $location, $shippingOption)['quote'];
    }

    /**
     * The order from the approved sheet, tied to the buttons' session.
     *
     * @param array<string, mixed> $payer
     *
     * @return array{orderId: string, returnUrl: string}
     */
    public function placeOrder(\Context $context, string $placement, string $sessionId, array $payer, string $shippingOption): array
    {
        $this->assertAvailable($placement, $context);
        $cart = $placement === Availability::PRODUCT ? $this->productCart($context, null) : $this->visitorCart($context);
        [$slot, $owner] = self::slot($placement, $cart);
        $stored = $this->sessions->stored($slot, $owner);
        if ($stored === null || $sessionId === '' || !hash_equals($stored->sessionId, $sessionId)) {
            throw new ExpressRestart('Your session expired. Please try again.');
        }
        $ships = !$cart->isVirtualCart();
        $shipping = \is_array($payer['shippingAddress'] ?? null) ? $payer['shippingAddress'] : [];
        $billing = \is_array($payer['billingAddress'] ?? null) && $payer['billingAddress'] !== [] ? $payer['billingAddress'] : $shipping;
        if ($ships && $shipping === []) {
            throw new OrderCannotBePaid('We need your shipping address. Please try again.');
        }
        if ($billing === []) {
            throw new OrderCannotBePaid('We need your billing address. Please use the checkout.');
        }
        $name = Payer::text($payer['name'] ?? '');
        $customer = $this->customer($context, Payer::text($payer['email'] ?? ''), $name !== '' ? $name : Payer::text($shipping['name'] ?? $billing['name'] ?? ''));
        $phone = Payer::text($payer['phone'] ?? '');
        $alias = $this->module->l('Express checkout', 'expresscheckout');
        $delivery = $ships ? $this->payers->address($shipping, $customer, $name, $phone, $alias) : null;
        $invoice = $delivery !== null && $billing === $shipping ? $delivery : $this->payers->address($billing, $customer, $name, $phone, $alias);
        $delivery = $delivery ?? $invoice;

        $cart->id_customer = (int) $customer->id;
        $cart->secure_key = (string) $customer->secure_key;
        $cart->update();
        $this->moveTo($cart, (int) $delivery->id, (int) $invoice->id);
        if ($ships) {
            $option = $shippingOption !== '' ? $shippingOption : Payer::text($payer['shippingOption']['id'] ?? '');
            $offered = $cart->getDeliveryOptionList(null, true)[(int) $delivery->id] ?? [];
            if ($option === '' || !isset($offered[$option])) {
                throw new OrderCannotBePaid('Please choose a shipping method.');
            }
            $cart->setDeliveryOption([(int) $delivery->id => $option]);
            $cart->update();
        }

        // PrestaShop offers payment methods for the context's cart and customer (its billing
        // country, the customer's groups).
        $previous = [$context->customer, $context->cart];
        $context->customer = $customer;
        $context->cart = $cart;
        try {
            $answer = $this->placement->place($context, (int) $cart->id, $sessionId, '', $slot);
        } finally {
            if ($placement === Availability::PRODUCT) {
                [$context->customer, $context->cart] = $previous;
            }
        }
        if (!empty($answer['remount']) || empty($answer['ready'])) {
            // The session can't take the order (it expired, say): the buttons start again on it.
            throw new ExpressRestart('Please try again.');
        }
        $this->logger->info('Express order placed', ['order_id' => (int) $answer['orderId'], 'placement' => $placement]);

        return ['orderId' => (string) $answer['orderId'], 'returnUrl' => (string) $answer['returnUrl']];
    }

    /**
     * @return array{0: string, 1: string} the session's slot and owner
     */
    private static function slot(string $placement, \Cart $cart): array
    {
        return [$placement === Availability::PRODUCT ? SessionStore::SLOT_EXPRESS : SessionStore::SLOT_CART, (string) $cart->id];
    }

    private function assertAvailable(string $placement, \Context $context): void
    {
        if (!$this->availability->enabled($placement, $context)) {
            throw new OrderCannotBePaid('Payment is unavailable right now. Please try again.');
        }
    }

    private function visitorCart(\Context $context): \Cart
    {
        $cart = $context->cart;
        if (!$cart instanceof \Cart || !\Validate::isLoadedObject($cart) || $cart->nbProducts() < 1 || $cart->orderExists()) {
            throw new OrderCannotBePaid('Your cart is empty.');
        }

        return $cart;
    }

    /**
     * The product page's own cart: with only the chosen product when one is given (the buttons
     * start), otherwise as the buttons started it.
     *
     * @param array<string, mixed>|null $product
     */
    private function productCart(\Context $context, ?array $product): \Cart
    {
        $cookie = $context->cookie;
        $customer = $context->customer;
        $customerId = $customer instanceof \Customer && \Validate::isLoadedObject($customer) && $customer->isLogged() ? (int) $customer->id : 0;
        $id = (int) CookieValue::get($cookie, self::COOKIE_CART);
        $cart = $id > 0 ? new \Cart($id) : null;
        $usable = $cart !== null && \Validate::isLoadedObject($cart) && !$cart->orderExists()
            && (int) $cart->id_shop === (int) $context->shop->id
            // A guest the sheet made belongs to this cart only until its order.
            && ($customerId === 0 || (int) $cart->id_customer === $customerId);
        if ($product === null) {
            if (!$usable || $cart === null || $cart->nbProducts() < 1) {
                throw new ExpressRestart('Your session expired. Please try again.');
            }

            return $cart;
        }
        if (!$usable || $cart === null) {
            $cart = new \Cart();
            $cart->id_shop = (int) $context->shop->id;
            $cart->id_shop_group = (int) $context->shop->id_shop_group;
            $cart->id_lang = (int) $context->language->id;
            $cart->id_currency = (int) $context->currency->id;
            $cart->id_customer = $customerId;
            $cart->id_guest = (int) CookieValue::get($cookie, 'id_guest');
            $cart->secure_key = $customerId > 0 ? (string) $customer->secure_key : md5(bin2hex(random_bytes(16)));
            $cart->add();
            CookieValue::set($cookie, self::COOKIE_CART, (string) $cart->id);
            $cookie->write();
        } elseif ((int) $cart->id_currency !== (int) $context->currency->id || (int) $cart->id_customer !== $customerId) {
            $cart->id_currency = (int) $context->currency->id;
            $cart->id_customer = $customerId;
            $cart->update();
        }
        $this->fill($context, $cart, $product);

        return $cart;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function fill(\Context $context, \Cart $cart, array $input): void
    {
        $productId = (int) ($input['id_product'] ?? 0);
        $quantity = max(1, (int) ($input['qty'] ?? 1));
        if (!$this->availability->productAllowed($productId, $context)) {
            throw new OrderCannotBePaid('This product can\'t be bought here. Please add it to your cart.');
        }
        $attribute = 0;
        if (\Product::getProductAttributesIds($productId) !== []) {
            $groups = [];
            foreach ((array) ($input['group'] ?? []) as $group => $value) {
                $groups[(int) $group] = (int) $value;
            }
            $attribute = $groups !== []
                ? (int) \Product::getIdProductAttributeByIdAttributes($productId, array_values($groups), true)
                : (int) \Product::getDefaultAttribute($productId);
        }
        foreach ($cart->getProducts(true) as $line) {
            $cart->deleteProduct((int) $line['id_product'], (int) $line['id_product_attribute'], (int) $line['id_customization']);
        }
        // PrestaShop's cart rules and prices look at the context's cart.
        $previous = $context->cart;
        $context->cart = $cart;
        try {
            $added = $cart->updateQty($quantity, $productId, $attribute, false, 'up', 0, null, false);
        } finally {
            $context->cart = $previous;
        }
        if ($added === -1 || $added < 0) {
            throw new OrderCannotBePaid('Please choose a larger quantity.');
        }
        if (!$added) {
            throw new OrderCannotBePaid('There are not enough products in stock.');
        }
    }

    private function customer(\Context $context, string $email, string $name): \Customer
    {
        $customer = $context->customer;
        if ($customer instanceof \Customer && \Validate::isLoadedObject($customer) && $customer->isLogged()) {
            return $customer;
        }
        if (!\Configuration::get('PS_GUEST_CHECKOUT_ENABLED')) {
            throw new OrderCannotBePaid('Please sign in to pay.');
        }

        return $this->payers->guest($context, $email, $name);
    }

    /**
     * Prices the cart (at a location, with a shipping option): the sheet's quote and its total.
     *
     * @param array{id_country: int, id_state: int, postcode: string, city: string}|null $location
     *
     * @return array{quote: array<string, mixed>, minor: int}
     */
    private function price(\Context $context, \Cart $cart, string $placement, ?array $location, string $shippingOption): array
    {
        $before = [(int) $cart->id_address_delivery, (int) $cart->id_address_invoice, $cart->delivery_option];
        $addressId = (int) $cart->id_address_delivery;
        try {
            if ($location !== null) {
                $addressId = $this->hiddenAddress($context, $cart, $location);
                $this->moveTo($cart, $addressId, $addressId);
            }

            return $this->totals($context, $cart, $addressId, $shippingOption);
        } finally {
            if ($location !== null && $placement !== Availability::PRODUCT) {
                // The visitor's cart keeps the addresses (and carrier) it had.
                $this->moveTo($cart, $before[0], $before[1]);
                $cart->delivery_option = $before[2];
                $cart->update();
            }
        }
    }

    /**
     * @return array{quote: array<string, mixed>, minor: int}
     */
    private function totals(\Context $context, \Cart $cart, int $addressId, string $shippingOption): array
    {
        $cart->getProducts(true);
        $currency = (string) (new \Currency((int) $cart->id_currency))->iso_code;
        $ships = !$cart->isVirtualCart();
        $languageId = (int) $context->language->id;
        $options = [];
        $chosen = '';
        if ($ships) {
            $list = $cart->getDeliveryOptionList(null, true);
            $offered = $list[$addressId] ?? (\count($list) === 1 ? reset($list) : []);
            $current = $cart->getDeliveryOption(null, true, false)[$addressId] ?? '';
            foreach ($offered as $key => $option) {
                $names = [];
                $delay = '';
                foreach ((array) ($option['carrier_list'] ?? []) as $carrier) {
                    $instance = $carrier['instance'] ?? null;
                    if ($instance instanceof \Carrier) {
                        $names[] = (string) $instance->name;
                        $delay = \is_array($instance->delay) ? (string) ($instance->delay[$languageId] ?? '') : (string) $instance->delay;
                    }
                }
                $options[(string) $key] = [
                    'id' => (string) $key,
                    'label' => $names !== [] ? implode(', ', $names) : $this->module->l('Shipping', 'expresscheckout'),
                    'amount' => Money::fromMinorUnits(self::minor($option['total_price_with_tax'] ?? 0, $currency), $currency),
                    'detail' => $delay,
                ];
            }
            $chosen = isset($options[$shippingOption]) ? $shippingOption : (isset($options[$current]) ? $current : (string) array_key_first($options));
            if ($chosen !== '') {
                $cart->setDeliveryOption([$addressId => $chosen]);
                $cart->update();
                // The chosen option first: the sheet shows the first one as selected.
                $options = [$chosen => $options[$chosen]] + $options;
            }
        }
        $total = self::minor($cart->getOrderTotal(true, \Cart::BOTH), $currency);
        $withoutTax = self::minor($cart->getOrderTotal(false, \Cart::BOTH), $currency);
        $lines = LineItems::build([
            'subtotal' => self::minor($cart->getOrderTotal(false, \Cart::ONLY_PRODUCTS), $currency),
            'discount' => -self::minor($cart->getOrderTotal(false, \Cart::ONLY_DISCOUNTS), $currency),
            'shipping' => $ships && $chosen !== '' ? self::minor($cart->getOrderTotal(false, \Cart::ONLY_SHIPPING), $currency) : 0,
            'tax' => $total - $withoutTax,
            'total' => $total,
        ], $ships, [
            'items' => $this->module->l('Items', 'expresscheckout'),
            'shipping' => $this->module->l('Shipping', 'expresscheckout'),
            'fees' => $this->module->l('Fees', 'expresscheckout'),
            'tax' => $this->module->l('Tax', 'expresscheckout'),
        ], $currency);
        $shopName = trim((string) \Configuration::get('PS_SHOP_NAME', null, null, (int) $cart->id_shop));

        return [
            'quote' => [
                'total' => ['amount' => Money::fromMinorUnits($total, $currency), 'label' => $shopName !== '' ? $shopName : $this->module->l('Total', 'expresscheckout')],
                'lineItems' => $lines,
                'shippingOptions' => array_values($options),
            ],
            'minor' => $total,
        ];
    }

    /**
     * The visitor's hidden address (deleted, so no address book shows it) at the sheet's location.
     *
     * @param array{id_country: int, id_state: int, postcode: string, city: string} $location
     */
    private function hiddenAddress(\Context $context, \Cart $cart, array $location): int
    {
        $id = (int) CookieValue::get($context->cookie, self::COOKIE_ADDRESS);
        $address = $id > 0 ? new \Address($id) : null;
        if ($address === null || !\Validate::isLoadedObject($address) || !$address->deleted || (int) $address->id_customer !== (int) $cart->id_customer || $address->isUsed()) {
            $address = new \Address();
        }
        $address->id_customer = (int) $cart->id_customer;
        $address->alias = 'Pay.com express quote';
        $address->firstname = 'Express';
        $address->lastname = 'Quote';
        $address->address1 = '-';
        $address->city = $location['city'] !== '' && \Validate::isCityName($location['city']) ? mb_substr($location['city'], 0, 64) : '-';
        $address->postcode = $location['postcode'];
        $address->id_country = $location['id_country'];
        $address->id_state = $location['id_state'];
        $address->deleted = true;
        $address->save();
        if ((int) $address->id !== $id) {
            CookieValue::set($context->cookie, self::COOKIE_ADDRESS, (string) $address->id);
            $context->cookie->write();
        }

        return (int) $address->id;
    }

    /** Puts the cart (and its products) at these addresses. */
    private function moveTo(\Cart $cart, int $delivery, int $invoice): void
    {
        $from = (int) $cart->id_address_delivery;
        if ($from !== $delivery) {
            $cart->updateAddressId($from, $delivery);
        }
        $cart->id_address_delivery = $delivery;
        $cart->id_address_invoice = $invoice;
        $cart->update();
    }

    /** @param mixed $amount */
    private static function minor($amount, string $currency): int
    {
        return Money::roundToMinorUnits(sprintf('%.6F', (float) $amount), $currency);
    }
}
