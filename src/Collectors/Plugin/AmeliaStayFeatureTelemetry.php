<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

/**
 * Feature telemetry of the free Amelia Stay plugin: its payment gateway, pricing and tax rules,
 * stay restrictions, amenities and cancellation policies. No gateway credential is read, and
 * nothing of an add-on's feature is (AmeliaStayCollector::ADD_ON_DATA_FILTER).
 */
final class AmeliaStayFeatureTelemetry
{
    /** Feature key and `amst_payments.gateway` value of the free plugin's payment gateway. */
    private const GATEWAY = 'square';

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
            $propertyTelemetry = self::collectPropertyTelemetry($wpdb, $demoPropertyId);
            $activePropertyCount = $propertyTelemetry['active_property_count'] ?? null;
            $features = [];

            $featureSources = [
                self::collectChargeRuleFeatures($wpdb, $demoPropertyId),
                self::collectPricingFeatures($wpdb, $demoPropertyId, $activePropertyCount),
            ];

            foreach ($featureSources as $sourceFeatures) {
                foreach ($sourceFeatures ?? [] as $featureKey => $value) {
                    $features[$featureKey] = $value;
                }
            }

            return self::buildResult(
                $propertyTelemetry['gateway'] ?? null,
                self::countSucceededGatewayPayments($wpdb, $demoPropertyId),
                $features
            );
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
     * Adds the gateway to the other features. Disabled with no history: left out entirely.
     * Disabled with history: metrics only.
     *
     * @param array{enabled: bool, configured: bool}|null $gateway null when it could not be read
     * @param int|null $usageCount null when it could not be read
     * @param array<string, bool> $features
     * @return array{
     *     features: array<string, bool>,
     *     feature_metrics: array<string, array{usage_count: int}>
     * }
     */
    private static function buildResult(?array $gateway, ?int $usageCount, array $features): array
    {
        $enabled = $gateway !== null && $gateway['enabled'];
        $featureMetrics = [];

        if ($enabled) {
            $features = [self::GATEWAY => $gateway['configured']] + $features;
        }

        if ($usageCount !== null && ($enabled || $usageCount > 0)) {
            $featureMetrics[self::GATEWAY] = ['usage_count' => $usageCount];
        }

        return [
            'features' => $features,
            'feature_metrics' => $featureMetrics,
        ];
    }

    /**
     * @param object $wpdb
     * @return array{
     *     gateway: array{enabled: bool, configured: bool},
     *     active_property_count: int
     * }|null
     */
    private static function collectPropertyTelemetry($wpdb, ?int $demoPropertyId): ?array
    {
        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $propertiesTable = $wpdb->prefix . 'amst_properties';
        // Whether an account and a location are chosen; the access tokens are not read.
        $sql = 'SELECT id, square_enabled, '
            . "(COALESCE(square_merchant_id, '') != '' AND COALESCE(square_location_id, '') != '') AS square_connected "
            . "FROM {$propertiesTable} WHERE status = 'active'";

        if ($demoPropertyId !== null) {
            $sql = self::appendDemoExclusion($wpdb, $sql, 'id', $demoPropertyId);
        }

        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage('Amelia Stay property telemetry query failed: ' . $wpdb->last_error);
            }

            return null;
        }

        $gateway = ['enabled' => false, 'configured' => false];
        $activePropertyCount = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $activePropertyCount++;

            if ((int) ($row['square_enabled'] ?? 0) === 1) {
                $gateway['enabled'] = true;
                if ((int) ($row['square_connected'] ?? 0) === 1) {
                    $gateway['configured'] = true;
                }
            }
        }

        return [
            'gateway' => $gateway,
            'active_property_count' => $activePropertyCount,
        ];
    }

    /**
     * @param object $wpdb
     * @return array<string, bool>|null
     */
    private static function collectChargeRuleFeatures($wpdb, ?int $demoPropertyId): ?array
    {
        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $chargeRulesTable = $wpdb->prefix . 'amst_charge_rules';
        $propertiesTable = $wpdb->prefix . 'amst_properties';
        $sql = 'SELECT cr.kind, cr.is_inclusive, cr.is_compound '
            . "FROM {$chargeRulesTable} cr "
            . "INNER JOIN {$propertiesTable} p ON p.id = cr.property_id "
            . 'WHERE cr.is_active = 1 '
            . 'AND cr.deleted_at IS NULL '
            . "AND p.status = 'active'";

        if ($demoPropertyId !== null) {
            $sql = self::appendDemoExclusion($wpdb, $sql, 'p.id', $demoPropertyId);
        }

        $sql .= ' GROUP BY cr.kind, cr.is_inclusive, cr.is_compound';

        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage('Amelia Stay charge rules query failed: ' . $wpdb->last_error);
            }

            return null;
        }

        $features = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $kind = strtolower(trim((string) ($row['kind'] ?? '')));
            if ($kind === 'tax') {
                $features['taxes'] = true;
                if ((int) ($row['is_inclusive'] ?? 0) === 1) {
                    $features['taxInclusive'] = true;
                } else {
                    $features['taxExclusive'] = true;
                }
                if ((int) ($row['is_compound'] ?? 0) === 1) {
                    $features['taxCompound'] = true;
                }
            } elseif ($kind === 'fee') {
                $features['fees'] = true;
            }
        }

        return $features;
    }

    /**
     * @param object $wpdb
     * @return array<string, bool>|null
     */
    private static function collectPricingFeatures(
        $wpdb,
        ?int $demoPropertyId,
        ?int $activePropertyCount
    ): ?array {
        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $prefix = $wpdb->prefix;
        $propertiesTable = $prefix . 'amst_properties';
        $skipGlobalForDemoOnly = ($demoPropertyId !== null && $activePropertyCount === 0);

        $queries = [];

        if (!$skipGlobalForDemoOnly) {
            $amenitiesTable = $prefix . 'amst_amenities';
            $queries['customAmenities'] = 'SELECT 1 AS present '
                . "FROM {$amenitiesTable} "
                . 'WHERE is_system = 0 LIMIT 1';
        }

        $ratePlansTable = $prefix . 'amst_rate_plans';
        $derivedSql = 'SELECT 1 AS present '
            . "FROM {$ratePlansTable} rp "
            . "INNER JOIN {$propertiesTable} p ON p.id = rp.property_id "
            . 'WHERE rp.parent_rate_plan_id IS NOT NULL '
            . "AND rp.status = 'active' "
            . "AND p.status = 'active'";
        if ($demoPropertyId !== null) {
            $derivedSql = self::appendDemoExclusion($wpdb, $derivedSql, 'p.id', $demoPropertyId);
        }
        $queries['derivedRatePlans'] = $derivedSql . ' LIMIT 1';

        $restrictionsTable = $prefix . 'amst_restrictions';
        $restrictionsSql = 'SELECT 1 AS present '
            . "FROM {$restrictionsTable} r "
            . "INNER JOIN {$propertiesTable} p ON p.id = r.property_id "
            . 'WHERE (r.min_los IS NOT NULL OR r.max_los IS NOT NULL OR r.cta = 1 OR r.ctd = 1 OR r.stop_sell = 1) '
            . "AND p.status = 'active'";
        if ($demoPropertyId !== null) {
            $restrictionsSql = self::appendDemoExclusion($wpdb, $restrictionsSql, 'p.id', $demoPropertyId);
        }
        $queries['restrictions'] = $restrictionsSql . ' LIMIT 1';

        $policiesTable = $prefix . 'amst_cancellation_policies';
        $rulesTable = $prefix . 'amst_cancellation_rules';
        $policiesSql = 'SELECT 1 AS present '
            . "FROM {$policiesTable} cp "
            . "INNER JOIN {$propertiesTable} p ON p.id = cp.property_id "
            . "LEFT JOIN {$rulesTable} cr ON cr.property_id = cp.property_id AND cr.policy_id = cp.id "
            . "WHERE p.status = 'active' "
            . "AND (cp.is_default = 0 OR cp.deposit_type != 'none' "
            . "OR (cr.id IS NOT NULL AND (cr.penalty_type != 'none' OR cr.days_before_checkin > 0)))";
        if ($demoPropertyId !== null) {
            $policiesSql = self::appendDemoExclusion($wpdb, $policiesSql, 'p.id', $demoPropertyId);
        }
        $queries['cancellationPolicies'] = $policiesSql . ' LIMIT 1';

        $features = [];
        $anySucceeded = false;

        foreach ($queries as $featureKey => $sql) {
            $present = self::hasMatchingRow($wpdb, $sql, $featureKey);
            if ($present === null) {
                continue;
            }
            $anySucceeded = true;
            if ($present) {
                $features[$featureKey] = true;
            }
        }

        return $anySucceeded ? $features : null;
    }

    /**
     * @param object $wpdb
     */
    private static function hasMatchingRow($wpdb, string $sql, string $featureKey): ?bool
    {
        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage("Amelia Stay {$featureKey} query failed: " . $wpdb->last_error);
            }

            return null;
        }

        return $rows !== [];
    }

    /**
     * @param object $wpdb
     * @return int|null null when the payments could not be read
     */
    private static function countSucceededGatewayPayments($wpdb, ?int $demoPropertyId): ?int
    {
        if (!method_exists($wpdb, 'get_results')) {
            return null;
        }

        $paymentsTable = $wpdb->prefix . 'amst_payments';
        $sql = 'SELECT COUNT(*) AS cnt '
            . "FROM {$paymentsTable} "
            . "WHERE kind = 'payment' "
            . "AND status = 'succeeded' "
            . 'AND deleted_at IS NULL '
            . "AND gateway = '" . self::GATEWAY . "'";

        if ($demoPropertyId !== null) {
            $sql = self::appendDemoExclusion($wpdb, $sql, 'property_id', $demoPropertyId);
        }

        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($sql, $output);

        $hasError = !empty($wpdb->last_error);
        if (!is_array($rows) || $hasError) {
            if ($hasError) {
                self::logDebugMessage('Amelia Stay payment count query failed: ' . $wpdb->last_error);
            }

            return null;
        }

        return max(0, (int) ($rows[0]['cnt'] ?? 0));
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
