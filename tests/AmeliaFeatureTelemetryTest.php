<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Melograno\UsageTracker\Collectors\Plugin\AmeliaFeatureTelemetry;
use Melograno\UsageTracker\Tests\Stubs\AmeliaConnectionStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaContainerStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaSettingsServiceStub;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/AmeliaFeatureTelemetryStubs.php';

\Melograno\UsageTracker\Tests\Stubs\AmeliaFeatureTelemetryStubLoader::load();

require_once __DIR__ . '/Stubs/AmeliaSettingsServiceStub.php';
require_once __DIR__ . '/Stubs/AmeliaContainerStub.php';

class AmeliaFeatureTelemetryTest extends TestCase
{
    public function testEnabledFeatureWithTableRecordsReturnsTrue(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['coupons' => true], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
        $this->assertStringContainsString('wp_amelia_coupons', $connection->queries[0]);
    }

    public function testEnabledFeatureWithoutTableRecordsReturnsFalse(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['packages' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['packages' => false], $result['features']);
        $this->assertStringContainsString('wp_amelia_packages', $connection->queries[0]);
    }

    public function testDisabledFeatureIsOmittedFromPayload(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => false, 'tax' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('coupons', $result['features']);
        $this->assertSame(['tax' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_taxes', $connection->queries[0]);
    }

    public function testStripeCredentialsStillReportInUseWhenConfigured(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            ['stripe' => true],
            [
                'payments' => [
                    'stripe' => [
                        'testMode' => true,
                        'testPublishableKey' => 'pk_test',
                        'testSecretKey' => 'sk_test',
                    ],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['stripe' => true], $result['features']);
        $this->assertSame(
            ['stripe' => ['usage_count' => 0]],
            $result['feature_metrics']
        );
    }

    public function testStripeTransactionCountReportedFromPaymentsTable(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['cnt' => 17]]);
        $settings = new AmeliaSettingsServiceStub(
            ['stripe' => true],
            [
                'payments' => [
                    'stripe' => [
                        'testMode' => false,
                        'livePublishableKey' => 'pk_live',
                        'liveSecretKey' => 'sk_live',
                    ],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(17, $result['feature_metrics']['stripe']['usage_count'] ?? null);
        $this->assertStringContainsString("gateway = 'stripe'", $connection->queries[1]);
    }

    public function testWebhooksConfiguredReturnsTrue(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            ['webhooks' => true],
            [
                'webHooks' => [
                    ['name' => 'Booking added', 'url' => 'https://example.com/hook'],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['webhooks' => true], $result['features']);
    }

    public function testCustomFieldsUsesTableExistsQuery(): void
    {
        $settings = new AmeliaSettingsServiceStub(['customFields' => true]);

        $connectionWithoutFields = new AmeliaConnectionStub();
        $connectionWithoutFields->setFetchQueue([['found' => 0]]);
        $containerWithoutFields = new AmeliaContainerStub([
            'app.connection' => $connectionWithoutFields,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $containerWithoutFields);

        $this->assertSame(['customFields' => false], $result['features']);
        $this->assertStringContainsString('wp_amelia_custom_fields', $connectionWithoutFields->queries[0]);

        $connectionWithFields = new AmeliaConnectionStub();
        $connectionWithFields->setFetchQueue([['found' => 1]]);
        $containerWithFields = new AmeliaContainerStub([
            'app.connection' => $connectionWithFields,
        ]);

        $resultWithRecords = AmeliaFeatureTelemetry::collect($settings, $containerWithFields);

        $this->assertSame(['customFields' => true], $resultWithRecords['features']);
    }

    public function testTableQueryFailureReturnsFalse(): void
    {
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['coupons' => false], $result['features']);
    }

    public function testGroupBookingIncludedWhenMultiBookingAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub();
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['groupBooking' => true], $result['features']);
        $this->assertStringContainsString('GROUP BY appointmentId', $connection->queries[0]);
    }

    public function testGroupBookingOmittedWhenNoMultiBookingAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('groupBooking', $result['features']);
        $this->assertSame(['coupons' => false], $result['features']);
    }

    public function testBuddyBossInUseReflectsBuddyBossPlatformAvailability(): void
    {
        $settings = new AmeliaSettingsServiceStub(['buddyboss' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        if (!defined('BP_PLATFORM_VERSION')) {
            $result = AmeliaFeatureTelemetry::collect($settings, $container);
            $this->assertSame(['buddyboss' => false], $result['features']);

            define('BP_PLATFORM_VERSION', '2.0.0');
        }

        $result = AmeliaFeatureTelemetry::collect($settings, $container);
        $this->assertSame(['buddyboss' => true], $result['features']);
    }

    public function testOnSiteReportsUsageFromPaymentsTable(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 1], ['cnt' => 4]]);
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['payments' => ['onSite' => true]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['onSite' => true], $result['features']);
        $this->assertSame(
            ['onSite' => ['usage_count' => 4]],
            $result['feature_metrics']
        );
    }

    public function testCartInUseReturnsTrueWhenCartAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(['cart' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['cart' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_appointments', $connection->queries[0]);
        $this->assertStringContainsString('parentId', $connection->queries[0]);
        $this->assertStringContainsString('recurringCycle', $connection->queries[0]);
    }

    public function testCartInUseReturnsFalseWhenNoCartAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['cart' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['cart' => false], $result['features']);
    }
}
