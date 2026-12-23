<?php

declare(strict_types=1);

namespace PayCom\PrestaShop\Config;

use PayCom\PrestaShop\Vendor\Commerce\Api\NoKeyReason;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Why the shop can't take payments for want of a key (commerce-core's NoKeyReason), in the module's own
 * words and the employee's language: which environment has no key, named as the settings page names
 * it (Mode, API keys and webhook secrets), and the ways out. Where Connect with Pay.com is available
 * (Deployment::connectAvailable()) the way out is connecting; where it isn't, entering the API key. Never
 * commerce-core's English, which says to connect and names another platform's setting.
 */
final class NoKeyMessages
{
    /** @var \Module|null */
    private $module;

    /** @var bool */
    private $connectAvailable;

    /**
     * @param \Module|null $module whose translations to use (keyed by this file); the English otherwise
     */
    public function __construct(?\Module $module, bool $connectAvailable)
    {
        $this->module = $module;
        $this->connectAvailable = $connectAvailable;
    }

    /** The text of a reason (NoKeyReason::of()). */
    public function message(string $reason): string
    {
        if ($this->connectAvailable) {
            $texts = [
                NoKeyReason::NOT_CONNECTED => $this->l('Connect Pay.com first.', 'nokeymessages'),
                NoKeyReason::NO_SANDBOX_KEY => $this->l('Mode is set to Sandbox, but only your production workspace is connected. Connect again and pick a sandbox, or set Mode to Live.', 'nokeymessages'),
                NoKeyReason::NO_LIVE_KEY => $this->l('Mode is set to Live, but only your sandbox is connected. Connect again and pick your production workspace, or set Mode to Sandbox.', 'nokeymessages'),
            ];
        } else {
            $texts = [
                NoKeyReason::NOT_CONNECTED => $this->l('Enter your Pay.com API key under API keys and webhook secrets first.', 'nokeymessages'),
                NoKeyReason::NO_SANDBOX_KEY => $this->l('Mode is set to Sandbox, but only a live API key is saved. Enter your sandbox API key under API keys and webhook secrets, or set Mode to Live.', 'nokeymessages'),
                NoKeyReason::NO_LIVE_KEY => $this->l('Mode is set to Live, but only a sandbox API key is saved. Enter your live API key under API keys and webhook secrets, or set Mode to Sandbox.', 'nokeymessages'),
            ];
        }

        return $texts[$reason] ?? $texts[NoKeyReason::NOT_CONNECTED];
    }

    /** Why the scope's active environment has no key, or null when it has one. */
    public function forScope(Settings $settings, Scope $scope): ?string
    {
        $reason = $settings->noKeyReason($scope);

        return $reason === null ? null : $this->message($reason);
    }

    /** PrestaShop's translation of a text of this file (Module::l(), which finds the literal texts above). */
    private function l(string $text, string $file): string
    {
        return $this->module !== null ? (string) $this->module->l($text, $file) : $text;
    }
}
