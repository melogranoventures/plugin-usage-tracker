<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

/**
 * Ivy Forms payment telemetry: connected gateways and their mode, payment counts by
 * status, gateway and currency, and a monthly history of succeeded payments.
 *
 * Counts only: amounts never leave the site. ivyforms_payments rows carry no live/test
 * flag, so every count includes test-mode payments; payment_gateway_modes says which
 * connected gateways are live.
 */
final class IvyFormsPaymentTelemetry
{
    /** Gateway ids, as stored in ivyforms_payments.paymentMethod and ivyforms_settings.payment. */
    private const GATEWAYS = ['stripe', 'paypal', 'square'];

    /** ivyforms_payments.status values (Lite FormSubmissionPaymentService::STATUS_*). */
    private const STATUSES = [
        'succeeded',
        'pending',
        'failed',
        'declined',
        'refunded',
        'disputed',
        'orphaned',
    ];

    /** Months of succeeded-payment history, the current month included. */
    private const HISTORY_MONTHS = 12;

    /** BI rejects the whole payload when any count is above this. */
    private const MAX_COUNT = 1000000;

    /**
     * @return array{
     *     features: array<string, bool>,
     *     feature_metrics: array<string, array{usage_count: int}>,
     *     profile: array<string, mixed>
     * }|null null when a payments query fails, so no gateway is reported as unused by mistake
     */
    public static function collect(): ?array
    {
        $profile = self::collectPaymentCounts();
        if ($profile === null) {
            return null;
        }

        $succeededByGateway = $profile['payment_methods'] ?? [];
        $settings = self::readPaymentSettings();

        $features = [];
        $metrics = [];
        $modes = [];
        foreach (self::GATEWAYS as $gateway) {
            $succeeded = (int) ($succeededByGateway[$gateway] ?? 0);
            if ($succeeded > 0) {
                $metrics[$gateway] = ['usage_count' => $succeeded];
            }

            $config = $settings[$gateway] ?? null;
            if (!is_array($config) || empty($config['connected'])) {
                continue;
            }

            // Connected = enabled; in use = at least one succeeded payment through it.
            $features[$gateway] = $succeeded > 0;

            $mode = self::gatewayMode($gateway, $config);
            if ($mode !== null) {
                $modes[$gateway] = $mode;
            }
        }

        if ($modes !== []) {
            $profile['payment_gateway_modes'] = $modes;
        }

        return [
            'features' => $features,
            'feature_metrics' => $metrics,
            'profile' => $profile,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readPaymentSettings(): array
    {
        $raw = get_option('ivyforms_settings');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        $payment = is_array($decoded) ? ($decoded['payment'] ?? null) : null;

        return is_array($payment) ? $payment : [];
    }

    /**
     * Stripe stores `livemode`, PayPal `environment`. Square keeps no mode in its
     * settings (Lite resolves it from constants or a middleware transient), so it has none.
     *
     * @param array<string, mixed> $config
     */
    private static function gatewayMode(string $gateway, array $config): ?string
    {
        switch ($gateway) {
            case 'stripe':
                return !empty($config['livemode']) ? 'live' : 'test';
            case 'paypal':
                return ($config['environment'] ?? 'sandbox') === 'live' ? 'live' : 'test';
            default:
                return null;
        }
    }

    /**
     * Profile counts from ivyforms_payments: empty when the table is missing (installs
     * from before payments), null when a query fails. Empty maps are left out: an empty
     * PHP array becomes JSON [] and fails BI validation.
     *
     * @return array<string, mixed>|null
     */
    private static function collectPaymentCounts(): ?array
    {
        global $wpdb;

        if (
            !isset($wpdb)
            || !is_object($wpdb)
            || !method_exists($wpdb, 'get_results')
            || !method_exists($wpdb, 'get_var')
        ) {
            return [];
        }

        $table = $wpdb->prefix . 'ivyforms_payments';
        $tableExists = self::tableExists($table);
        if ($tableExists === null) {
            return null;
        }
        if (!$tableExists) {
            return [];
        }

        $byStatus = self::groupedCounts("SELECT LOWER(status) AS k, COUNT(*) AS n FROM `{$table}` GROUP BY k");
        $succeeded = "FROM `{$table}` WHERE status = 'succeeded'";
        $byMethod = self::groupedCounts("SELECT LOWER(paymentMethod) AS k, COUNT(*) AS n {$succeeded} GROUP BY k");
        $byCurrency = self::groupedCounts("SELECT UPPER(currency) AS k, COUNT(*) AS n {$succeeded} GROUP BY k");
        $byMonth = self::groupedCounts(
            "SELECT DATE_FORMAT(dateCreated, '%Y-%m') AS k, COUNT(*) AS n {$succeeded}"
            . " AND dateCreated >= '" . self::historyStart() . "' GROUP BY k"
        );
        $formsCount = $wpdb->get_var("SELECT COUNT(DISTINCT formId) {$succeeded}");
        $formsFailed = self::queryFailed('payment forms count');

        if ($byStatus === null || $byMethod === null || $byCurrency === null || $byMonth === null || $formsFailed) {
            return null;
        }

        $profile = [
            'payments_count' => self::clamp(array_sum($byStatus)),
            'payment_forms_count' => self::clamp((int) $formsCount),
        ];

        $maps = [
            'payment_statuses' => self::filterKeys($byStatus, static function (string $key): bool {
                return in_array($key, self::STATUSES, true);
            }),
            'payment_methods' => self::filterKeys($byMethod, static function (string $key): bool {
                return in_array($key, self::GATEWAYS, true);
            }),
            'payment_currencies' => self::filterKeys($byCurrency, static function (string $key): bool {
                return preg_match('/^[A-Z]{3}$/', $key) === 1;
            }),
            'payments_by_month' => self::filterKeys($byMonth, static function (string $key): bool {
                return preg_match('/^\d{4}-\d{2}$/', $key) === 1;
            }),
        ];
        foreach ($maps as $key => $map) {
            if ($map !== []) {
                $profile[$key] = $map;
            }
        }

        return $profile;
    }

    /**
     * Runs a `SELECT <key> AS k, COUNT(*) AS n ... GROUP BY k` query; SQL normalizes the keys.
     *
     * @return array<string, int>|null null when the query fails
     */
    private static function groupedCounts(string $sql): ?array
    {
        global $wpdb;

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (self::queryFailed('payment counts') || !is_array($rows)) {
            return null;
        }

        $counts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['k'] ?? ''));
            if ($key === '') {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + max(0, (int) ($row['n'] ?? 0));
        }

        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @param callable(string): bool $allowed
     * @return array<string, int>
     */
    private static function filterKeys(array $counts, callable $allowed): array
    {
        $filtered = [];
        foreach ($counts as $key => $count) {
            $key = (string) $key;
            if ($count > 0 && $allowed($key)) {
                $filtered[$key] = self::clamp($count);
            }
        }

        return $filtered;
    }

    private static function clamp(int $count): int
    {
        return min(self::MAX_COUNT, max(0, $count));
    }

    /**
     * First day of the oldest reported month. dateCreated is site-local time
     * (current_time('mysql')), so the window is computed on the same clock.
     */
    private static function historyStart(): string
    {
        $now = function_exists('current_time') ? (string) current_time('mysql') : gmdate('Y-m-d H:i:s');
        $timestamp = strtotime($now . ' UTC');
        if ($timestamp === false) {
            $timestamp = time();
        }

        $month = (int) gmdate('n', $timestamp) - (self::HISTORY_MONTHS - 1);

        return gmdate('Y-m-01 00:00:00', (int) gmmktime(0, 0, 0, $month, 1, (int) gmdate('Y', $timestamp)));
    }

    /**
     * wpdb::get_var() returns null on a missing table instead of throwing, and prints the
     * MySQL error, so the Lite table has to be ruled out before querying it. Null when the
     * probe itself fails, so a failed probe is not read as a missing table.
     */
    private static function tableExists(string $table): ?bool
    {
        global $wpdb;

        if (method_exists($wpdb, 'prepare') && method_exists($wpdb, 'esc_like')) {
            $query = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table));
        } else {
            $query = "SHOW TABLES LIKE '" . str_replace(['\\', "'"], '', $table) . "'";
        }

        $found = $wpdb->get_var($query);
        if (self::queryFailed('payments table probe')) {
            return null;
        }

        return is_string($found) && $found !== '';
    }

    /**
     * Whether the last query failed. Logged only under WP_DEBUG: a telemetry probe must
     * never add noise to a production error log.
     */
    private static function queryFailed(string $context): bool
    {
        global $wpdb;

        if (empty($wpdb->last_error)) {
            return false;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[melograno/usage-tracker] ivyForms ' . $context . ' failed: ' . $wpdb->last_error);
        }

        return true;
    }
}
