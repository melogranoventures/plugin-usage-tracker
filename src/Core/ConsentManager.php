<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Core;

class ConsentManager
{
    private string $optionName;

    public function __construct(string $optionName)
    {
        $this->optionName = $optionName;
    }

    public function isConfigured(): bool
    {
        return get_option($this->optionName, null) !== null;
    }

    public function isEnabled(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        return (bool) get_option($this->optionName, false);
    }

    public function enable(): void
    {
        update_option($this->optionName, 1, true);
    }

    public function disable(): void
    {
        update_option($this->optionName, 0, true);
    }

    public function delete(): void
    {
        delete_option($this->optionName);
        delete_option($this->declinedOptionName());
    }

    /**
     * Whether a person turned tracking off (settings, wizard or API), as opposed to the
     * off state a default or an upgrade migration stored.
     */
    public function isDeclined(): bool
    {
        return (bool) get_option($this->declinedOptionName(), false);
    }

    public function markDeclined(): void
    {
        update_option($this->declinedOptionName(), 1, true);
    }

    public function clearDeclined(): void
    {
        delete_option($this->declinedOptionName());
    }

    private function declinedOptionName(): string
    {
        return $this->optionName . '_declined';
    }
}
