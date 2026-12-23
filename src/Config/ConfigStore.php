<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * PrestaShop's configuration table, per scope. Reading a shop's value falls back to "all shops"
 * as PrestaShop's own Configuration::get() does; deleting a shop's value lets it fall back again.
 */
interface ConfigStore
{
    /** The value for a shop (or all shops), with PrestaShop's fallback; '' when unset. */
    public function get(string $key, Scope $scope): string;

    /** Only the value saved at exactly this scope, without fallback; null when none is. */
    public function own(string $key, Scope $scope): ?string;

    public function set(string $key, string $value, Scope $scope): void;

    public function delete(string $key, Scope $scope): void;
}
