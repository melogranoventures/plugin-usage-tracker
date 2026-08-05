<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use AmeliaBooking\Domain\Services\Settings\SettingsService;

/**
 * Phase 1 Amelia F&I telemetry: report enabled features; payment gateways use credential presence as value.
 */
final class AmeliaFeatureTelemetry
{
    /** @var list<string> */
    private const FEATURE_CODES = [
        'customFields',
        'customNotifications',
        'tax',
        'invoices',
        'coupons',
        'depositPayment',
        'timezones',
        'extras',
        'recurringAppointments',
        'recurringEvents',
        'packages',
        'customPricing',
        'cart',
        'waitingListAppointments',
        'waitingList',
        'tickets',
        'eTickets',
        'resources',
        'employeeBadge',
        'eventTags',
        'noShowTag',
        'webhooks',
        'apis',
    ];

    /** @var list<string> */
    private const INTEGRATION_CODES = [
        'googleCalendar',
        'appleCalendar',
        'outlookCalendar',
        'ivy',
        'zoom',
        'facebookPixel',
        'googleAnalytics',
        'lessonSpace',
        'recaptcha',
        'whatsapp',
        'googleSocialLogin',
        'facebookSocialLogin',
        'mailchimp',
        'buddyboss',
    ];

    /** @var list<string> */
    private const PAYMENT_GATEWAY_CODES = [
        'stripe',
        'payPal',
        'mollie',
        'square',
        'razorpay',
        'barion',
        'wc',
    ];

    /**
     * @return array<string, bool> enabled features; payment gateways true when credentials exist
     */
    public static function collect(SettingsService $settingsService): array
    {
        $features = [];

        foreach (self::FEATURE_CODES as $code) {
            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = false;
            }
        }

        foreach (self::INTEGRATION_CODES as $code) {
            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = false;
            }
        }

        foreach (self::PAYMENT_GATEWAY_CODES as $code) {
            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = self::paymentGatewayHasCredentials($settingsService, $code);
            }
        }

        if (self::shouldReportOnSite($settingsService)) {
            $features['onSite'] = false;
        }

        return $features;
    }

    private static function shouldReportOnSite(SettingsService $settingsService): bool
    {
        $onSite = $settingsService->getSetting('payments', 'onSite');

<<<<<<< Updated upstream
        return $onSite === true || $onSite === 1 || $onSite === '1';
=======
    private static function depositPaymentInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();
        $condition = "depositPayment IS NOT NULL AND depositPayment != 'disabled'";

        return self::tableHasRecords($connection, ServicesTable::getTableName(), $condition)
            || self::tableHasRecords($connection, PackagesTable::getTableName(), $condition)
            || self::tableHasRecords($connection, EventsTable::getTableName(), $condition);
    }

    private static function cartInUse(Container $container): bool
    {
        $appointments = AppointmentsTable::getTableName();
        $services = ServicesTable::getTableName();

        return self::tableHasRecords(
            $container->getDatabaseConnection(),
            $appointments,
            "EXISTS (
                SELECT 1
                FROM {$appointments} child
                INNER JOIN {$appointments} parent ON child.parentId = parent.id
                LEFT JOIN {$services} s ON child.serviceId = s.id
                WHERE child.parentId IS NOT NULL
                  AND (
                    child.serviceId != parent.serviceId
                    OR s.recurringCycle IS NULL
                    OR s.recurringCycle = ''
                    OR s.recurringCycle = 'disabled'
                  )
            )"
        );
    }

    private static function waitingListEnabledInSettingsCondition(): string
    {
        return "settings IS NOT NULL
            AND settings != ''
            AND settings REGEXP '\"waitingList\":\\\\{[^}]*\"enabled\"[[:space:]]*:[[:space:]]*true'";
    }

    private static function timezonesInUse(SettingsService $settingsService, Container $container): bool
    {
        $defaultTimeZone = self::getDefaultTimeZone($settingsService);
        $table = UsersTable::getTableName();

        return self::executeQuery(
            $container->getDatabaseConnection(),
            "SELECT EXISTS (
                SELECT 1
                FROM {$table}
                WHERE type = 'provider'
                  AND timeZone IS NOT NULL
                  AND timeZone != ''
                  AND timeZone != :defaultTimeZone
                LIMIT 1
            ) AS found",
            [':defaultTimeZone' => $defaultTimeZone]
        );
    }

    private static function getDefaultTimeZone(SettingsService $settingsService): string
    {
        return (string) $settingsService->getSetting('wordpress', 'timeZoneString');
    }

    /**
     * @return array{byDuration: bool, byNumberOfPeople: bool, byDateAndTime: bool}
     */
    private static function collectCustomPricingUsage(Container $container): array
    {
        $usage = [
            'byDuration' => false,
            'byNumberOfPeople' => false,
            'byDateAndTime' => false,
        ];

        try {
            $table = ServicesTable::getTableName();
            $rows = self::fetchAllRows(
                $container->getDatabaseConnection(),
                "SELECT customPricing FROM {$table}
                 WHERE customPricing IS NOT NULL
                   AND customPricing != ''"
            );

            foreach ($rows as $row) {
                $customPricing = json_decode((string) ($row['customPricing'] ?? ''), true);
                if (!is_array($customPricing)) {
                    continue;
                }

                if (!$usage['byDuration'] && self::isDurationCustomPricingInUse($customPricing)) {
                    $usage['byDuration'] = true;
                }

                if (!$usage['byNumberOfPeople'] && self::isNumberOfPeopleCustomPricingInUse($customPricing)) {
                    $usage['byNumberOfPeople'] = true;
                }

                if (!$usage['byDateAndTime'] && self::isDateAndTimeCustomPricingInUse($customPricing)) {
                    $usage['byDateAndTime'] = true;
                }

                if ($usage['byDuration'] && $usage['byNumberOfPeople'] && $usage['byDateAndTime']) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            self::logDebugException('Amelia custom pricing check failed', $e);
        }

        return $usage;
    }

    /**
     * @param array<string, mixed> $customPricing
     */
    private static function isDurationCustomPricingInUse(array $customPricing): bool
    {
        $enabled = $customPricing['enabled'] ?? null;

        if ($enabled !== true && $enabled !== 'duration') {
            return false;
        }

        return !empty($customPricing['durations']);
    }

    /**
     * @param array<string, mixed> $customPricing
     */
    private static function isNumberOfPeopleCustomPricingInUse(array $customPricing): bool
    {
        if (($customPricing['enabled'] ?? null) !== 'person') {
            return false;
        }

        return !empty($customPricing['persons']);
    }

    /**
     * @param array<string, mixed> $customPricing
     */
    private static function isDateAndTimeCustomPricingInUse(array $customPricing): bool
    {
        if (($customPricing['enabled'] ?? null) !== 'period') {
            return false;
        }

        $periods = $customPricing['periods'] ?? null;
        if (!is_array($periods)) {
            return false;
        }

        foreach ($periods['default'] ?? [] as $defaultPeriod) {
            if (!is_array($defaultPeriod)) {
                continue;
            }

            if (!empty($defaultPeriod['days'])) {
                return true;
            }
        }

        foreach ($periods['custom'] ?? [] as $customPeriod) {
            if (!is_array($customPeriod)) {
                continue;
            }

            if (self::customPricingPeriodHasDates($customPeriod['dates'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $dates
     */
    private static function customPricingPeriodHasDates($dates): bool
    {
        if (!is_array($dates)) {
            return false;
        }

        if (isset($dates['start'], $dates['end'])) {
            return $dates['start'] !== '' && $dates['end'] !== '';
        }

        return isset($dates[0], $dates[1]) && $dates[0] !== '' && $dates[1] !== '';
    }

    private static function zoomInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();

        return self::tableHasRecords(
            $connection,
            UsersTable::getTableName(),
            "type = 'provider' AND zoomUserId IS NOT NULL AND zoomUserId != ''"
        ) || self::tableHasRecords(
            $connection,
            EventsTable::getTableName(),
            'zoomUserId IS NOT NULL AND zoomUserId != \'\''
        );
    }

    private static function lessonSpaceInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();

        return self::tableHasRecords(
            $connection,
            AppointmentsTable::getTableName(),
            "lessonSpace IS NOT NULL AND lessonSpace != ''"
        ) || self::tableHasRecords(
            $connection,
            EventsPeriodsTable::getTableName(),
            "lessonSpace IS NOT NULL AND lessonSpace != ''"
        );
    }

    private static function webhooksInUse(SettingsService $settingsService): bool
    {
        $webhooks = $settingsService->getCategorySettings('webHooks');

        return !empty($webhooks);
    }

    private static function apisInUse(SettingsService $settingsService): bool
    {
        $apiKeys = $settingsService->getSetting('apiKeys', 'apiKeys');

        return !empty($apiKeys);
    }

    private static function mailchimpConfigured(SettingsService $settingsService): bool
    {
        return self::nonEmpty($settingsService->getSetting('mailchimp', 'accessToken'))
            && self::nonEmpty($settingsService->getSetting('mailchimp', 'list'))
            && self::nonEmpty($settingsService->getSetting('mailchimp', 'server'));
    }

    private static function recaptchaConfigured(SettingsService $settingsService): bool
    {
        $recaptcha = $settingsService->getSetting('general', 'googleRecaptcha');

        return self::nonEmpty($recaptcha['siteKey'] ?? null)
            && self::nonEmpty($recaptcha['secret'] ?? null);
    }

    private static function whatsappInUse(Container $container): bool
    {
        return self::tableHasRecords(
            $container->getDatabaseConnection(),
            NotificationsLogTable::getTableName(),
            "messageId IS NOT NULL AND messageId != ''"
        );
    }

    private static function ivyInUse(): bool
    {
        if (!class_exists(\AmeliaBooking\Infrastructure\WP\Integrations\PluginInstaller::class)) {
            return false;
        }

        if (!\AmeliaBooking\Infrastructure\WP\Integrations\PluginInstaller::isPluginActive('ivyforms')) {
            return false;
        }

        if (class_exists(\AmeliaBooking\Infrastructure\WP\Integrations\IvyForms\IvyFormsService::class)) {
            $forms = \AmeliaBooking\Infrastructure\WP\Integrations\IvyForms\IvyFormsService::getForms();

            return is_array($forms) && $forms !== [];
        }

        return true;
    }

    private static function buddyBossInUse(): bool
    {
        if (function_exists('Amelia_BB_Platform_is_active')) {
            return Amelia_BB_Platform_is_active();
        }
        return false;
    }

    private static function hasGroupBookingUsage(Container $container): bool
    {
        try {
            return self::tableHasRecords(
                $container->getDatabaseConnection(),
                ServicesTable::getTableName(),
                'maxCapacity > 1'
            );
        } catch (\Throwable $e) {
            self::logDebugException('Amelia group booking check failed', $e);

            return false;
        }
    }

    private static function hasMultilingualSupportUsage(SettingsService $settingsService): bool
    {
        try {
            $usedLanguages = $settingsService->getSetting('general', 'usedLanguages');

            return !empty($usedLanguages);
        } catch (\Throwable $e) {
            self::logDebugException('Amelia multilingual support check failed', $e);

            return false;
        }
    }

    private static function hasMultipleLocationsUsage(Container $container): bool
    {
        try {
            $table = LocationsTable::getTableName();

            return self::executeQuery(
                $container->getDatabaseConnection(),
                "SELECT COUNT(*) >= 2 AS found FROM {$table}"
            );
        } catch (\Throwable $e) {
            self::logDebugException('Amelia multiple locations check failed', $e);

            return false;
        }
    }

    private static function hasSmtpUsage(SettingsService $settingsService): bool
    {
        try {
            if ($settingsService->getSetting('notifications', 'mailService') !== 'smtp') {
                return false;
            }

            return self::nonEmpty($settingsService->getSetting('notifications', 'smtpHost'))
                && self::nonEmpty($settingsService->getSetting('notifications', 'smtpPort'))
                && self::nonEmpty($settingsService->getSetting('notifications', 'smtpUsername'))
                && self::nonEmpty($settingsService->getSetting('notifications', 'smtpPassword'));
        } catch (\Throwable $e) {
            self::logDebugException('Amelia SMTP check failed', $e);

            return false;
        }
    }

    /**
     * @param object $connection
     */
    private static function tableHasRecords($connection, string $table, string $where = '1=1'): bool
    {
        return self::executeQuery(
            $connection,
            "SELECT EXISTS (SELECT 1 FROM {$table} WHERE {$where} LIMIT 1) AS found"
        );
    }

    /**
     * @param object $connection
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|false
     */
    private static function fetchRow($connection, string $sql, array $params = [])
    {
        $statement = $connection->prepare($sql);
        $statement->execute($params);

        $row = $statement->fetch();

        return is_array($row) ? $row : false;
    }

    /**
     * @param object $connection
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private static function fetchAllRows($connection, string $sql, array $params = []): array
    {
        $statement = $connection->prepare($sql);
        $statement->execute($params);

        if (!method_exists($statement, 'fetchAll')) {
            return [];
        }

        $rows = $statement->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param object $connection
     * @param array<int|string, mixed> $params
     */
    private static function executeQuery($connection, string $sql, array $params = []): bool
    {
        $row = self::fetchRow($connection, $sql, $params);

        return $row !== false && !empty($row['found']);
    }

    /**
     * @param list<string> $gateways
     * @return array<string, int>
     */
    private static function paymentGatewayTransactionCounts(Container $container, array $gateways): array
    {
        $counts = array_fill_keys($gateways, 0);
        if ($gateways === []) {
            return $counts;
        }

        try {
            $table = PaymentsTable::getTableName();
            $quotedGateways = array_map(
                static function (string $gateway): string {
                    return "'" . str_replace("'", "''", $gateway) . "'";
                },
                $gateways
            );
            $inList = implode(', ', $quotedGateways);

            $rows = self::fetchAllRows(
                $container->getDatabaseConnection(),
                "SELECT gateway, COUNT(*) AS cnt FROM {$table} WHERE gateway IN ({$inList}) GROUP BY gateway"
            );

            foreach ($rows as $row) {
                $gateway = (string) ($row['gateway'] ?? '');
                if (array_key_exists($gateway, $counts)) {
                    $counts[$gateway] = (int) ($row['cnt'] ?? 0);
                }
            }
        } catch (\Throwable $e) {
            self::logDebugException('Amelia payment gateway transaction counts failed', $e);
        }

        return $counts;
>>>>>>> Stashed changes
    }

    private static function paymentGatewayHasCredentials(SettingsService $settingsService, string $code): bool
    {
        $settings = $settingsService->getSetting('payments', $code);
        if (!is_array($settings)) {
            return false;
        }

        switch ($code) {
            case 'stripe':
                return self::hasStripeCredentials($settings);
            case 'payPal':
                return self::hasPayPalCredentials($settings);
            case 'mollie':
                return self::hasMollieCredentials($settings);
            case 'square':
                return self::hasSquareCredentials($settings);
            case 'razorpay':
                return self::hasRazorpayCredentials($settings);
            case 'barion':
                return self::hasBarionCredentials($settings);
            case 'wc':
                return !empty($settings['enabled']);
            default:
                return false;
        }
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasStripeCredentials(array $settings): bool
    {
        if (!empty($settings['testMode'])) {
            return self::nonEmpty($settings['testPublishableKey'] ?? null)
                && self::nonEmpty($settings['testSecretKey'] ?? null);
        }

        return self::nonEmpty($settings['livePublishableKey'] ?? null)
            && self::nonEmpty($settings['liveSecretKey'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasPayPalCredentials(array $settings): bool
    {
        if (!empty($settings['sandboxMode'])) {
            return self::nonEmpty($settings['testApiClientId'] ?? null)
                && self::nonEmpty($settings['testApiSecret'] ?? null);
        }

        return self::nonEmpty($settings['liveApiClientId'] ?? null)
            && self::nonEmpty($settings['liveApiSecret'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasMollieCredentials(array $settings): bool
    {
        if (!empty($settings['testMode'])) {
            return self::nonEmpty($settings['testApiKey'] ?? null);
        }

        return self::nonEmpty($settings['liveApiKey'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasSquareCredentials(array $settings): bool
    {
        return self::nonEmpty($settings['accessToken'] ?? null)
            && self::nonEmpty($settings['locationId'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasRazorpayCredentials(array $settings): bool
    {
        if (!empty($settings['testMode'])) {
            return self::nonEmpty($settings['testKeyId'] ?? null)
                && self::nonEmpty($settings['testKeySecret'] ?? null);
        }

        return self::nonEmpty($settings['liveKeyId'] ?? null)
            && self::nonEmpty($settings['liveKeySecret'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasBarionCredentials(array $settings): bool
    {
        if (!empty($settings['sandboxMode'])) {
            return self::nonEmpty($settings['sandboxPOSKey'] ?? null)
                && self::nonEmpty($settings['payeeEmail'] ?? null);
        }

        return self::nonEmpty($settings['livePOSKey'] ?? null)
            && self::nonEmpty($settings['payeeEmail'] ?? null);
    }

    /**
     * @param mixed $value
     */
    private static function nonEmpty($value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== '';
    }
}
