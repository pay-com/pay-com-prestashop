<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Where a setting or a key is saved: every shop (all shops), or one shop of a multistore. Shop
 * groups share their shops' settings through "all shops"; keys are never kept per group, so a
 * group never ends up with a key no shop of it set up.
 */
final class Scope
{
    /** @var int|null null: all shops */
    public $shopId;

    /** @var int|null */
    public $shopGroupId;

    public function __construct(?int $shopId = null, ?int $shopGroupId = null)
    {
        $this->shopId = $shopId !== null && $shopId > 0 ? $shopId : null;
        $this->shopGroupId = $this->shopId !== null && $shopGroupId !== null && $shopGroupId > 0 ? $shopGroupId : null;
    }

    public static function all(): self
    {
        return new self();
    }

    public static function shop(int $shopId, int $shopGroupId): self
    {
        return new self($shopId, $shopGroupId);
    }

    /** The scope of a shop, its group read from PrestaShop. */
    public static function ofShop(int $shopId): self
    {
        return new self($shopId, (int) \Shop::getGroupFromShop($shopId, true));
    }

    public function isAllShops(): bool
    {
        return $this->shopId === null;
    }

    public function key(): string
    {
        return $this->shopId === null ? 'all' : 'shop:' . $this->shopId;
    }
}
