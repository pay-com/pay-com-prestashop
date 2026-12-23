<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Cards;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @phpstan-type Card array{id: int, customer_id: int, payment_method_id: string, public_id: string, brand: string, last4: string, exp_month: int, exp_year: int, environment: string, active: bool}
 */
interface CardStore
{
    /**
     * Keeps a card once per customer, payment method and environment.
     *
     * @param array{customer_id: int, shop_id: int, customer_reference: string, payment_method_id: string, public_id: string, brand: string, last4: string, exp_month: int, exp_year: int, environment: string} $card
     */
    public function add(array $card): void;

    /**
     * @return Card|null
     */
    public function byPublicId(string $publicId): ?array;

    /**
     * Active cards of the customer in this environment.
     *
     * @return array<int, Card>
     */
    public function forCustomer(int $customerId, string $environment): array;

    public function deactivate(int $id): void;

    public function syncDue(int $customerId, string $environment, int $every): bool;

    public function synced(int $customerId, string $environment): void;
}
