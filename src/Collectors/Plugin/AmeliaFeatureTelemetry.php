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

        return $onSite === true || $onSite === 1 || $onSite === '1';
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
