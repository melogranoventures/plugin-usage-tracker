<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

/**
 * Ivy Forms feature telemetry: integrations, configured features, and template usage.
 */
final class IvyFormsFeatureTelemetry
{
    /** @var array<string, string> settings/integrationSettings slug => telemetry key */
    private const INTEGRATION_KEYS = [
        'wpdatatables' => 'wpdatatables',
        'ameliabooking' => 'ameliabooking',
        'google_sheets' => 'google_sheets',
        'mailchimp' => 'mailchimp',
        'webhooks' => 'webhooks',
        'zapier' => 'zapier',
        'public-api' => 'public_api',
        'public_api' => 'public_api',
        'salesforce' => 'salesforce',
    ];

    /** @var array<string, string> DB field type => telemetry key */
    private const FIELD_TYPE_KEYS = [
        'signature' => 'signature',
        'likert' => 'likert',
        'nps' => 'nps',
        'password' => 'password',
        'html' => 'rich_text',
        'date' => 'date_time',
        'time' => 'date_time',
        'datetime' => 'date_time',
        'section' => 'section',
    ];

    /**
     * @return array{
     *     features: array<string, bool>,
     *     templates: array<string, int>
     * }
     */
    public static function collect(): array
    {
        $features = [];
        $templates = [];

        try {
            $settings = self::readSettings();
            $features = array_merge(
                $features,
                self::collectIntegrations($settings),
                self::collectConfiguredFeatures($settings)
            );
            $templates = self::collectTemplates();
        } catch (\Throwable $e) {
            return [
                'features' => [],
                'templates' => [],
            ];
        }

        return [
            'features' => $features,
            'templates' => $templates,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readSettings(): array
    {
        $raw = get_option('ivyforms_settings');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, bool>
     */
    private static function collectIntegrations(array $settings): array
    {
        $integrations = $settings['integrations'] ?? [];
        if (!is_array($integrations)) {
            $integrations = [];
        }

        $formUsage = self::formIntegrationUsage();
        $tableUsage = self::integrationTableUsage();

        $features = [];
        $telemetryKeys = array_unique(array_values(self::INTEGRATION_KEYS));

        foreach ($telemetryKeys as $telemetryKey) {
            $config = self::integrationConfig($integrations, $telemetryKey);
            $globallyEnabled = is_array($config) && !empty($config['enabled']);
            $inUse = !empty($formUsage[$telemetryKey]) || !empty($tableUsage[$telemetryKey]);

            if (!$globallyEnabled && !$inUse) {
                continue;
            }

            // Globally enabled: bool = actually in use. Usage without global toggle: true.
            $features[$telemetryKey] = $globallyEnabled ? $inUse : true;
        }

        return $features;
    }

    /**
     * @param array<string, mixed> $integrations
     * @return array<string, mixed>|null
     */
    private static function integrationConfig(array $integrations, string $telemetryKey): ?array
    {
        $candidates = [$telemetryKey];
        if ($telemetryKey === 'public_api') {
            $candidates[] = 'public-api';
        }

        foreach ($candidates as $key) {
            if (isset($integrations[$key]) && is_array($integrations[$key])) {
                return $integrations[$key];
            }
        }

        return null;
    }

    /**
     * @return array<string, bool>
     */
    private static function formIntegrationUsage(): array
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_col')) {
            return [];
        }

        $table = $wpdb->prefix . 'ivyforms_forms';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_col("SELECT integrationSettings FROM `{$table}`");
        if (!is_array($rows)) {
            return [];
        }

        $usage = [];
        foreach ($rows as $raw) {
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $slug => $config) {
                if (!is_array($config) || empty($config['enabled'])) {
                    continue;
                }
                $telemetryKey = self::INTEGRATION_KEYS[$slug] ?? null;
                if ($telemetryKey === null) {
                    continue;
                }
                $usage[$telemetryKey] = true;
            }
        }

        return $usage;
    }

    /**
     * @return array<string, bool>
     */
    private static function integrationTableUsage(): array
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return [];
        }

        $usage = [];
        $prefix = $wpdb->prefix . 'ivyforms_';

        $queries = [
            'google_sheets' => "SELECT COUNT(*) FROM `{$prefix}google_sheets` WHERE enabled = 1",
            'webhooks' => "SELECT COUNT(*) FROM `{$prefix}webhooks` WHERE enabled = 1",
            'zapier' => "SELECT COUNT(*) FROM `{$prefix}zapier_subscribers`",
        ];

        foreach ($queries as $key => $sql) {
            try {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $count = (int) $wpdb->get_var($sql);
                if ($count > 0) {
                    $usage[$key] = true;
                }
            } catch (\Throwable $e) {
                // Pro tables may be absent on lite installs.
            }
        }

        return $usage;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, bool>
     */
    private static function collectConfiguredFeatures(array $settings): array
    {
        $features = [];

        if (self::hasConversationalForms()) {
            $features['conversational'] = true;
        }

        if (self::hasMultipageForms()) {
            $features['multipage'] = true;
        }

        foreach (self::usedFieldTypeKeys() as $key) {
            $features[$key] = true;
        }

        if (self::hasSmartLogic()) {
            $features['smart_logic'] = true;
        }

        if (self::hasMultipleConfirmations()) {
            $features['multiple_confirmations'] = true;
        }

        $security = $settings['security'] ?? [];
        if (is_array($security)) {
            if (self::isCaptchaConfigured($security['recaptcha'] ?? null)) {
                $features['recaptcha'] = true;
            }
            if (self::isCaptchaConfigured($security['turnstile'] ?? null)) {
                $features['turnstile'] = true;
            }
            if (self::isCaptchaConfigured($security['hcaptcha'] ?? null)) {
                $features['hcaptcha'] = true;
            }
        }

        $general = $settings['general'] ?? [];
        if (is_array($general) && !empty($general['mcp_enabled'])) {
            $features['mcp'] = true;
        }

        return $features;
    }

    private static function hasConversationalForms(): bool
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return false;
        }

        $table = $wpdb->prefix . 'ivyforms_forms';
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM `{$table}` WHERE formType = 'conversational'"
        );

        return $count > 0;
    }

    private static function hasMultipageForms(): bool
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_col')) {
            return false;
        }

        $table = $wpdb->prefix . 'ivyforms_forms';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_col("SELECT settings FROM `{$table}`");
        if (!is_array($rows)) {
            return false;
        }

        foreach ($rows as $raw) {
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            $pages = $decoded['pages'] ?? null;
            if (is_array($pages) && count($pages) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function usedFieldTypeKeys(): array
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_col')) {
            return [];
        }

        $table = $wpdb->prefix . 'ivyforms_fields';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $types = $wpdb->get_col("SELECT DISTINCT type FROM `{$table}` WHERE type IS NOT NULL AND type <> ''");
        if (!is_array($types)) {
            return [];
        }

        $keys = [];
        foreach ($types as $type) {
            if (!is_string($type)) {
                continue;
            }
            $key = self::FIELD_TYPE_KEYS[$type] ?? null;
            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    private static function hasSmartLogic(): bool
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return false;
        }

        $prefix = $wpdb->prefix . 'ivyforms_';
        foreach (['notifications', 'confirmations'] as $suffix) {
            $table = $prefix . $suffix;
            $count = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM `{$table}`
                 WHERE smartLogic IS NOT NULL
                   AND smartLogic <> ''
                   AND smartLogic <> '[]'
                   AND smartLogic <> '{}'"
            );
            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    private static function hasMultipleConfirmations(): bool
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return false;
        }

        $table = $wpdb->prefix . 'ivyforms_confirmations';
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM (
                SELECT formId FROM `{$table}`
                GROUP BY formId
                HAVING COUNT(*) > 1
             ) AS multi"
        );

        return $count > 0;
    }

    /**
     * @param mixed $config
     */
    private static function isCaptchaConfigured($config): bool
    {
        if (!is_array($config)) {
            return false;
        }

        $siteKey = isset($config['siteKey']) ? trim((string) $config['siteKey']) : '';
        $secretKey = isset($config['secretKey']) ? trim((string) $config['secretKey']) : '';

        return $siteKey !== '' && $secretKey !== '';
    }

    /**
     * @return array<string, int>
     */
    private static function collectTemplates(): array
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_results')) {
            return [];
        }

        $table = $wpdb->prefix . 'ivyforms_forms';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT templateId, COUNT(*) AS cnt
             FROM `{$table}`
             WHERE templateId IS NOT NULL AND templateId <> ''
             GROUP BY templateId",
            defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A'
        );

        if (!is_array($rows)) {
            return [];
        }

        $templates = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = isset($row['templateId']) ? trim((string) $row['templateId']) : '';
            if ($id === '' || strlen($id) > 128) {
                continue;
            }
            $templates[$id] = (int) ($row['cnt'] ?? 0);
        }

        return $templates;
    }
}
