<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

/**
 * Amelia Stay feature telemetry: payment gateway enablement, configuration, and succeeded counts.
 */
final class AmeliaStayFeatureTelemetry
{
    /**
     * Maps telemetry feature keys to amst_payments.gateway column values.
     *
     * @var array<string, string>
     */
    private const PAYMENT_GATEWAY_MAP = [
        'stripe' => 'stripe',
        'payPal' => 'paypal',
        'square' => 'square',
    ];

    /**
     * @return array{
     *     features: array<string, bool>,
     *     feature_metrics: array<string, array{usage_count: int}>
     * }
     */
    public static function collect(?object $wpdb = null, ?int $demoPropertyId = null): array
    {
        if ($wpdb === null) {
            global $wpdb;
        }

        if (!is_object($wpdb) || !isset($wpdb->prefix) || !is_string($wpdb->prefix)) {
            return self::emptyResult();
        }

        if ($demoPropertyId === null) {
            $demoPropertyId = self::resolveDemoPropertyId();
        } elseif ($demoPropertyId <= 0) {
            $demoPropertyId = null;
        }

        try {
            $gatewayStates = self::collectGatewayStates($wpdb, $demoPropertyId);
            $usageCounts = self::collectSucceededPaymentCounts($wpdb, $demoPropertyId);

            return self::buildResult($gatewayStates, $usageCounts);
        } catch (\Throwable $e) {
            self::logDebugException('Amelia Stay feature telemetry failed', $e);

            return self::emptyResult();
        }
    }

    /**
     * @return array{features: array<string, bool>, feature_metrics: array<string, array{usage_count: int}>}
     */
    private static function emptyResult(): array
    {
        return [
            'features' => [],
            'feature_metrics' => [],
        ];
    }

    /**
     * @param array<string, array{enabled: bool, configured: bool}>|null $gatewayStates
     * @param array<string, int>|null $usageCounts
     * @return array{
     *     features: array<string, bool>,
     *     feature_metrics: array<string, array{usage_count: int}>
     * }
     */
    private static function buildResult(?array $gatewayStates, ?array $usageCounts): array
    {
        if ($gatewayStates === null && $usageCounts === null) {
            return self::emptyResult();
        }

        $features = [];
        $featureMetrics = [];

        foreach (array_keys(self::PAYMENT_GATEWAY_MAP) as $code) {
            $state = $gatewayStates !== null
                ? ($gatewayStates[$code] ?? ['enabled' => false, 'configured' => false])
                : ['enabled' => false, 'configured' => false];
            $enabled = $state['enabled'];

            if ($usageCounts === null) {
                if ($enabled) {
                    $features[$code] = $state['configured'];
                }

                continue;
            }

            $usageCount = $usageCounts[$code] ?? 0;

            // Disabled with no history: omit entirely. Disabled with history: metrics only.
            if (!$enabled && $usageCount === 0) {
                continue;
            }

            if ($enabled) {
                $features[$code] = $state['configured'];
            }

            $featureMetrics[$code] = [
                'usage_count' => $usageCount,
            ];
        }

        return [
            'features' => $features,
            'feature_metrics' => $featureMetrics,
        ];
    }

    /**
     * @param object $wpdb
     * @return array<string, array{enabled: bool, configured: bool}>|null
     */
    private static function collectGatewayStates($wpdb, ?int $demoPropertyId): ?array
    {
        $states = [];
        foreach (array_keys(self::PAYMENT_GATEWAY_MAP) as $code) {
            $states[$code] = ['enabled' => false, 'configured' => false];
        }

        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $propertiesTable = $wpdb->prefix . 'amst_properties';
        $sql = 'SELECT id, '
            . 'stripe_enabled, stripe_publishable_key, stripe_account_id, stripe_access_token, stripe_livemode, '
            . 'paypal_enabled, paypal_merchant_id, paypal_refresh_token, paypal_livemode, '
            . 'square_enabled, square_merchant_id, square_location_id, square_access_token, square_refresh_token '
            . "FROM {$propertiesTable} WHERE status = 'active'";

        if ($demoPropertyId !== null) {
            $sql = self::appendDemoExclusion($wpdb, $sql, 'id', $demoPropertyId);
        }

        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage('Amelia Stay property gateway query failed: ' . $wpdb->last_error);
            }

            return null;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            if ((int) ($row['stripe_enabled'] ?? 0) === 1) {
                $states['stripe']['enabled'] = true;
                if (self::hasStripeCredentials($row)) {
                    $states['stripe']['configured'] = true;
                }
            }

            if ((int) ($row['paypal_enabled'] ?? 0) === 1) {
                $states['payPal']['enabled'] = true;
                if (self::hasPayPalCredentials($row)) {
                    $states['payPal']['configured'] = true;
                }
            }

            if ((int) ($row['square_enabled'] ?? 0) === 1) {
                $states['square']['enabled'] = true;
                if (self::hasSquareCredentials($row)) {
                    $states['square']['configured'] = true;
                }
            }
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hasStripeCredentials(array $row): bool
    {
        return trim((string) ($row['stripe_publishable_key'] ?? '')) !== ''
            && trim((string) ($row['stripe_access_token'] ?? '')) !== ''
            && strpos(trim((string) ($row['stripe_account_id'] ?? '')), 'acct_') === 0
            && ($row['stripe_livemode'] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hasPayPalCredentials(array $row): bool
    {
        return trim((string) ($row['paypal_merchant_id'] ?? '')) !== ''
            && trim((string) ($row['paypal_refresh_token'] ?? '')) !== ''
            && ($row['paypal_livemode'] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hasSquareCredentials(array $row): bool
    {
        return trim((string) ($row['square_merchant_id'] ?? '')) !== ''
            && trim((string) ($row['square_location_id'] ?? '')) !== ''
            && trim((string) ($row['square_access_token'] ?? '')) !== ''
            && trim((string) ($row['square_refresh_token'] ?? '')) !== '';
    }

    /**
     * @param object $wpdb
     * @return array<string, int>|null
     */
    private static function collectSucceededPaymentCounts($wpdb, ?int $demoPropertyId): ?array
    {
        $counts = array_fill_keys(array_keys(self::PAYMENT_GATEWAY_MAP), 0);

        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $paymentsTable = $wpdb->prefix . 'amst_payments';
        $sql = 'SELECT gateway, COUNT(*) AS cnt '
            . "FROM {$paymentsTable} "
            . "WHERE kind = 'payment' "
            . "AND status = 'succeeded' "
            . 'AND deleted_at IS NULL '
            . "AND gateway IN ('stripe', 'paypal', 'square')";

        if ($demoPropertyId !== null) {
            $sql = self::appendDemoExclusion($wpdb, $sql, 'property_id', $demoPropertyId);
        }

        $sql .= ' GROUP BY gateway';

        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage('Amelia Stay payment count query failed: ' . $wpdb->last_error);
            }

            return null;
        }

        $reverseMap = array_flip(self::PAYMENT_GATEWAY_MAP);

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $gateway = strtolower(trim((string) ($row['gateway'] ?? '')));
            if (!isset($reverseMap[$gateway])) {
                continue;
            }

            $code = $reverseMap[$gateway];
            $counts[$code] = max(0, (int) ($row['cnt'] ?? 0));
        }

        return $counts;
    }

    /**
     * @param object $wpdb
     */
    private static function appendDemoExclusion($wpdb, string $sql, string $column, int $demoPropertyId): string
    {
        $clause = " AND {$column} != %d";
        if (method_exists($wpdb, 'prepare')) {
            return (string) $wpdb->prepare($sql . $clause, $demoPropertyId);
        }

        return $sql . " AND {$column} != " . (int) $demoPropertyId;
    }

    public static function resolveDemoPropertyId(): ?int
    {
        if (!function_exists('get_option')) {
            return null;
        }

        $demo = get_option('ameliastay_demo', null);
        if (!is_array($demo) || !isset($demo['property_id'])) {
            return null;
        }

        $propertyId = (int) $demo['property_id'];

        return $propertyId > 0 ? $propertyId : null;
    }

    private static function logDebugException(string $context, \Throwable $e): void
    {
        self::logDebugMessage($context . ': ' . $e->getMessage());
    }

    private static function logDebugMessage(string $message): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        error_log('[melograno/usage-tracker] ' . $message);
    }
}
