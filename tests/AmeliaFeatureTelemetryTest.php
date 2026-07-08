<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Melograno\UsageTracker\Collectors\Plugin\AmeliaFeatureTelemetry;
use Melograno\UsageTracker\Tests\Stubs\AmeliaConnectionStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaContainerStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaCountRepositoryStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaCustomFieldRepositoryStub;
use Melograno\UsageTracker\Tests\Stubs\AmeliaSettingsServiceStub;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/AmeliaFeatureTelemetryStubs.php';

\Melograno\UsageTracker\Tests\Stubs\AmeliaFeatureTelemetryStubLoader::load();

require_once __DIR__ . '/Stubs/AmeliaSettingsServiceStub.php';
require_once __DIR__ . '/Stubs/AmeliaContainerStub.php';

class AmeliaFeatureTelemetryTest extends TestCase
{
    public function testEnabledFeatureWithRepositoryRecordsReturnsTrue(): void
    {
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'domain.coupon.repository' => new AmeliaCountRepositoryStub(2),
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['coupons' => true], $features);
    }

    public function testEnabledFeatureWithoutRepositoryRecordsReturnsFalse(): void
    {
        $settings = new AmeliaSettingsServiceStub(['packages' => true]);
        $container = new AmeliaContainerStub([
            'domain.bookable.package.repository' => new AmeliaCountRepositoryStub(0),
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['packages' => false], $features);
    }

    public function testDisabledFeatureIsOmittedFromPayload(): void
    {
        $settings = new AmeliaSettingsServiceStub(['coupons' => false, 'tax' => true]);
        $container = new AmeliaContainerStub([
            'domain.tax.repository' => new AmeliaCountRepositoryStub(1),
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('coupons', $features);
        $this->assertSame(['tax' => true], $features);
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

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['stripe' => true], $features);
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

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['webhooks' => true], $features);
    }

    public function testCustomFieldsUsesRepositoryCollectionLength(): void
    {
        $settings = new AmeliaSettingsServiceStub(['customFields' => true]);
        $container = new AmeliaContainerStub([
            'domain.customField.repository' => new AmeliaCustomFieldRepositoryStub(0),
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['customFields' => false], $features);

        $containerWithFields = new AmeliaContainerStub([
            'domain.customField.repository' => new AmeliaCustomFieldRepositoryStub(1),
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $featuresWithRecords = AmeliaFeatureTelemetry::collect($settings, $containerWithFields);

        $this->assertSame(['customFields' => true], $featuresWithRecords);
    }

    public function testRepositoryFailureReturnsFalse(): void
    {
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['coupons' => false], $features);
    }

    public function testGroupBookingIncludedWhenMultiBookingAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub();
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['groupBooking' => true], $features);
        $this->assertStringContainsString('GROUP BY appointmentId', $connection->queries[0]);
    }

    public function testGroupBookingOmittedWhenNoMultiBookingAppointmentExists(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'domain.coupon.repository' => new AmeliaCountRepositoryStub(0),
            'app.connection' => $connection,
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('groupBooking', $features);
        $this->assertSame(['coupons' => false], $features);
    }

    public function testOnSiteReportsUsageFromPaymentsTable(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['payments' => ['onSite' => true]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $features = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['onSite' => true], $features);
    }
}
