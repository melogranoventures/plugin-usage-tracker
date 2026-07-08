<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\ExtrasTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\PackagesTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\ServicesTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\AppointmentsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\CustomerBookingsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\CustomerBookingsToEventsPeriodsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\EventsPeriodsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\EventsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\EventsTagsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\EventsTicketsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Notification\NotificationsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Payment\PaymentsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\User\Provider\ProvidersGoogleCalendarTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\User\Provider\ProvidersOutlookCalendarTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\User\UsersTable;

/**
 * Phase 2 Amelia F&I telemetry: report enabled features with in-use signals from DB/settings.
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
        'groupBooking',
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
     * @return array<string, bool> enabled features; true when the feature/integration is in use
     */
    public static function collect(SettingsService $settingsService, Container $container): array
    {
        $features = [];

        foreach (self::FEATURE_CODES as $code) {
            if ($code === 'groupBooking') {
                if (self::hasGroupBookingUsage($container)) {
                    $features[$code] = true;
                }
                continue;
            }

            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = self::isFeatureInUse($code, $settingsService, $container);
            }
        }

        foreach (self::INTEGRATION_CODES as $code) {
            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = self::isFeatureInUse($code, $settingsService, $container);
            }
        }

        foreach (self::PAYMENT_GATEWAY_CODES as $code) {
            if ($settingsService->isFeatureEnabled($code)) {
                $features[$code] = self::paymentGatewayHasCredentials($settingsService, $code);
            }
        }

        if (self::shouldReportOnSite($settingsService)) {
            $features['onSite'] = self::isFeatureInUse('onSite', $settingsService, $container);
        }

        return $features;
    }

    private static function isFeatureInUse(string $code, SettingsService $settingsService, Container $container): bool
    {
        try {
            switch ($code) {
                case 'coupons':
                    return self::repositoryHasRecords($container->get('domain.coupon.repository'));
                case 'packages':
                    return self::repositoryHasRecords($container->get('domain.bookable.package.repository'));
                case 'tax':
                    return self::repositoryHasRecords($container->get('domain.tax.repository'));
                case 'resources':
                    return self::repositoryHasRecords($container->get('domain.bookable.resource.repository'));
                case 'customFields':
                    return self::customFieldsInUse($container);
                case 'customNotifications':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        NotificationsTable::getTableName(),
                        'customName IS NOT NULL'
                    );
                case 'extras':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        ExtrasTable::getTableName()
                    );
                case 'eventTags':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        EventsTagsTable::getTableName()
                    );
                case 'tickets':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        EventsTicketsTable::getTableName()
                    );
                case 'invoices':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        PaymentsTable::getTableName(),
                        'invoiceNumber IS NOT NULL'
                    );
                case 'depositPayment':
                    return self::depositPaymentInUse($container);
                case 'customPricing':
                    return self::customPricingInUse($container);
                case 'recurringAppointments':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        ServicesTable::getTableName(),
                        "recurringCycle IS NOT NULL AND recurringCycle != ''"
                    );
                case 'recurringEvents':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        EventsTable::getTableName(),
                        "recurringCycle IS NOT NULL AND recurringCycle != ''"
                    );
                case 'waitingListAppointments':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        CustomerBookingsTable::getTableName(),
                        "status = 'waiting' AND appointmentId IS NOT NULL"
                    );
                case 'waitingList':
                    return self::waitingListInUse($container);
                case 'eTickets':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        CustomerBookingsTable::getTableName(),
                        'qrCodes IS NOT NULL AND qrCodes != \'\''
                    );
                case 'employeeBadge':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        UsersTable::getTableName(),
                        "type = 'provider' AND badgeId IS NOT NULL"
                    );
                case 'noShowTag':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        CustomerBookingsTable::getTableName(),
                        "status = 'no-show'"
                    );
                case 'webhooks':
                    return self::webhooksInUse($settingsService);
                case 'apis':
                    return self::apisInUse($settingsService);
                case 'onSite':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        PaymentsTable::getTableName(),
                        "gateway = 'onSite'"
                    );
                case 'cart':
                    // Cart usage is not persisted in Amelia DB; enabled-but-unused stays false.
                    return false;
                case 'timezones':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        UsersTable::getTableName(),
                        "type = 'provider' AND timeZone IS NOT NULL AND timeZone != ''"
                    );
                case 'googleCalendar':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        ProvidersGoogleCalendarTable::getTableName()
                    );
                case 'outlookCalendar':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        ProvidersOutlookCalendarTable::getTableName()
                    );
                case 'appleCalendar':
                    return self::tableHasRecords(
                        $container->getDatabaseConnection(),
                        UsersTable::getTableName(),
                        "type = 'provider' AND appleCalendarId IS NOT NULL AND appleCalendarId != ''"
                    );
                case 'zoom':
                    return self::zoomInUse($container);
                case 'lessonSpace':
                    return self::lessonSpaceInUse($container);
                case 'mailchimp':
                    return self::mailchimpConfigured($settingsService);
                case 'facebookPixel':
                    return self::nonEmpty($settingsService->getSetting('facebookPixel', 'id'));
                case 'googleAnalytics':
                    return self::nonEmpty($settingsService->getSetting('googleAnalytics', 'id'));
                case 'recaptcha':
                    return self::recaptchaConfigured($settingsService);
                case 'whatsapp':
                    return self::whatsappConfigured($settingsService);
                case 'googleSocialLogin':
                    return !empty($settingsService->getSetting('socialLogin', 'enableGoogleLogin'));
                case 'facebookSocialLogin':
                    return !empty($settingsService->getSetting('socialLogin', 'enableFacebookLogin'));
                case 'ivy':
                    return self::ivyInUse();
                case 'buddyboss':
                    return self::buddyBossInUse();
                default:
                    return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function shouldReportOnSite(SettingsService $settingsService): bool
    {
        $onSite = $settingsService->getSetting('payments', 'onSite');

        return $onSite;
    }

    private static function customFieldsInUse(Container $container): bool
    {
        $repository = $container->get('domain.customField.repository');

        $collection = $repository->getAll();

        return $collection->length() > 0;
    }

    private static function depositPaymentInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();
        $condition = "depositPayment IS NOT NULL AND depositPayment != 'disabled'";

        return self::tableHasRecords($connection, ServicesTable::getTableName(), $condition)
            || self::tableHasRecords($connection, PackagesTable::getTableName(), $condition)
            || self::tableHasRecords($connection, EventsTable::getTableName(), $condition);
    }

    private static function customPricingInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();

        return self::tableHasRecords($connection, ServicesTable::getTableName(), 'customPricing = 1')
            || self::tableHasRecords($connection, EventsTable::getTableName(), 'customPricing = 1');
    }

    private static function waitingListInUse(Container $container): bool
    {
        $connection = $container->getDatabaseConnection();

        if (self::tableHasRecords(
            $connection,
            EventsTicketsTable::getTableName(),
            'waitingListSpots > 0'
        )) {
            return true;
        }

        $bookingsTable = CustomerBookingsTable::getTableName();
        $eventBookingsTable = CustomerBookingsToEventsPeriodsTable::getTableName();

        return self::executeQuery(
            $connection,
            "SELECT EXISTS (
                SELECT 1
                FROM {$bookingsTable} cb
                INNER JOIN {$eventBookingsTable} cbe ON cbe.customerBookingId = cb.id
                WHERE cb.status = 'waiting'
                LIMIT 1
            ) AS found"
        );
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
        $webhooks = $settingsService->getSetting('webHooks');

        return is_array($webhooks) && $webhooks !== [];
    }

    private static function apisInUse(SettingsService $settingsService): bool
    {
        $apiKeys = $settingsService->getSetting('apiKeys', 'apiKeys');

        return is_array($apiKeys) && $apiKeys !== [];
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
        if (!is_array($recaptcha)) {
            return false;
        }

        return !empty($recaptcha['enabled'])
            && self::nonEmpty($recaptcha['siteKey'] ?? null)
            && self::nonEmpty($recaptcha['secret'] ?? null);
    }

    private static function whatsappConfigured(SettingsService $settingsService): bool
    {
        return self::nonEmpty($settingsService->getSetting('notifications', 'whatsAppPhoneID'))
            && self::nonEmpty($settingsService->getSetting('notifications', 'whatsAppAccessToken'))
            && self::nonEmpty($settingsService->getSetting('notifications', 'whatsAppBusinessID'));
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
        if (!defined('AMELIA_PATH')) {
            return false;
        }

        return is_dir(AMELIA_PATH . 'extensions/buddyboss-platform-addon');
    }

    private static function hasGroupBookingUsage(Container $container): bool
    {
        try {
            $connection = $container->getDatabaseConnection();
            $table = CustomerBookingsTable::getTableName();

            return self::executeQuery(
                $connection,
                "SELECT EXISTS (
                    SELECT 1
                    FROM (
                        SELECT appointmentId
                        FROM {$table}
                        WHERE appointmentId IS NOT NULL
                        GROUP BY appointmentId
                        HAVING COUNT(*) > 1
                        LIMIT 1
                    ) grouped
                ) AS found"
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param object $repository
     */
    private static function repositoryHasRecords($repository): bool
    {
        return (int) $repository->getCount([]) > 0;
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
     */
    private static function executeQuery($connection, string $sql, array $params = []): bool
    {
        $statement = $connection->prepare($sql);
        
        $statement->execute($params);

        $row = $statement->fetch();

        return is_array($row) && !empty($row['found']);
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
