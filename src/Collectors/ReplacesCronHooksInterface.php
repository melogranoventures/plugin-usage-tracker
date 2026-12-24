<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors;

/**
 * Optional contract for a collector whose cron hook was renamed.
 *
 * At boot the tracker moves an event still scheduled under a former name to
 * PluginCollectorInterface::getCronHookName(), at the time it was due, and unschedules the
 * former name. Turning tracking off and deactivating the host plugin clear both names.
 */
interface ReplacesCronHooksInterface
{
    /**
     * @return list<string> Former cron hook names; empty when the hook was never renamed.
     */
    public function getReplacedCronHookNames(): array;
}
