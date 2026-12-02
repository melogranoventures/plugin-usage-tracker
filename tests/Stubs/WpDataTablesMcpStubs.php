<?php

declare(strict_types=1);

namespace WDTMCP\Infrastructure\WP\MCP;

/**
 * Stands in for the wpDataTables MCP feature gate, which the plugin loads at boot.
 * Off by default so suites that never set it keep their exact feature lists.
 */
final class WdtmcpFeatureGate
{
    /** @var bool */
    public static $enabled = false;

    public static function isEnabled(): bool
    {
        return self::$enabled;
    }
}
