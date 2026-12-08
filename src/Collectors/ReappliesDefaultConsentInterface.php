<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors;

/**
 * Marks a collector whose default consent can change after the first boot.
 *
 * Amelia Stay and IvyForms turn telemetry on by default only when their Pro plugin is active,
 * and the default is stored on the first boot of the base plugin. Buyers activate the base
 * plugin before Pro (IvyForms Pro requires it), so the stored default stays off even once Pro
 * is active.
 *
 * For a collector with this interface, every boot applies the default again while consent
 * is off and the admin notice is still armed. An armed notice means nobody has answered it:
 * dismissing the notice or turning tracking off in the host settings dismisses it, so those
 * opt-outs are kept.
 */
interface ReappliesDefaultConsentInterface extends ConsentNoticeCollectorInterface
{
}
