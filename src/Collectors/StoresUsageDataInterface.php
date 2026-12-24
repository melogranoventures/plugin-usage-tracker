<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors;

/**
 * Optional contract for a collector that keeps options of its own besides consent and notice.
 */
interface StoresUsageDataInterface
{
    /**
     * Deletes them; called by UsageTracker::deleteStoredOptions() when the host is uninstalled.
     */
    public function deleteStoredData(): void;
}
