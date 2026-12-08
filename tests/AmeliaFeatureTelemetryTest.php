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
                        'enabled' => true,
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

    public function testStripeNotInUseWhenDisabledOnPaymentsSettings(): void
    {
        $connection = new AmeliaConnectionStub();
        // groupBooking + multipleLocations checks run before payment gateway counts.
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $connection->setFetchAllResult([['gateway' => 'stripe', 'cnt' => 12]]);
        $settings = new AmeliaSettingsServiceStub(
            ['stripe' => true],
            [
                'payments' => [
                    'stripe' => [
                        'enabled' => false,
                        'testMode' => true,
                        'testPublishableKey' => 'pk_test',
                        'testSecretKey' => 'sk_test',
                    ],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['stripe' => false], $result['features']);
        $this->assertSame(
            ['stripe' => ['usage_count' => 12]],
            $result['feature_metrics']
        );
    }

    public function testStripeTransactionCountKeptWhenFeatureNoLongerEnabled(): void
    {
        $connection = new AmeliaConnectionStub();
        // groupBooking + multipleLocations checks run before payment gateway counts.
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $connection->setFetchAllResult([['gateway' => 'stripe', 'cnt' => 9]]);
        $settings = new AmeliaSettingsServiceStub(
            ['stripe' => false],
            [
                'payments' => [
                    'stripe' => [
                        'enabled' => false,
                    ],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('stripe', $result['features']);
        $this->assertSame(
            ['stripe' => ['usage_count' => 9]],
            $result['feature_metrics']
        );
    }

    public function testStripeTransactionCountReportedFromPaymentsTable(): void
    {
        $connection = new AmeliaConnectionStub();
        // groupBooking + multipleLocations checks run before payment gateway counts.
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $connection->setFetchAllResult([['gateway' => 'stripe', 'cnt' => 17]]);
        $settings = new AmeliaSettingsServiceStub(
            ['stripe' => true],
            [
                'payments' => [
                    'stripe' => [
                        'enabled' => true,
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
        $this->assertStringContainsString('GROUP BY gateway', $connection->queries[2]);
        $this->assertStringContainsString("'stripe'", $connection->queries[2]);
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

    public function testGroupBookingIncludedWhenServiceAllowsMultiplePersons(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub();
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['groupBooking' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_services', $connection->queries[0]);
        $this->assertStringContainsString('maxCapacity > 1', $connection->queries[0]);
    }

    public function testGroupBookingOmittedWhenNoServiceAllowsMultiplePersons(): void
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

    public function testMultilingualSupportIncludedWhenAdditionalLanguageEnabled(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['general' => ['usedLanguages' => ['fr_FR']]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['multilingualSupport' => true], $result['features']);
    }

    public function testMultilingualSupportOmittedWhenNoAdditionalLanguageEnabled(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(
            ['coupons' => true],
            ['general' => ['usedLanguages' => []]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('multilingualSupport', $result['features']);
        $this->assertSame(['coupons' => false], $result['features']);
    }

    public function testMultipleLocationsIncludedWhenAtLeastTwoLocationsExist(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub();
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['multipleLocations' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_locations', $connection->queries[1]);
        $this->assertStringContainsString('COUNT(*) >= 2', $connection->queries[1]);
    }

    public function testMultipleLocationsOmittedWhenFewerThanTwoLocationsExist(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('multipleLocations', $result['features']);
        $this->assertSame(['coupons' => false], $result['features']);
    }

    public function testSmtpIncludedWhenSmtpMailServiceConfigured(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            [],
            [
                'notifications' => [
                    'mailService' => 'smtp',
                    'smtpHost' => 'smtp.example.com',
                    'smtpPort' => '587',
                    'smtpUsername' => 'user@example.com',
                    'smtpPassword' => 'secret',
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['smtp' => true], $result['features']);
    }

    public function testWelcomeOnboardingCompletedEmitsCompletedFlag(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['activation' => ['welcomeOnboardingOutcome' => 'completed']]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['welcomeOnboardingCompleted' => true], $result['features']);
        $this->assertArrayNotHasKey('welcomeOnboardingSkipped', $result['features']);
    }

    public function testWelcomeOnboardingSkippedEmitsSkippedAndStepFlags(): void
    {
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['activation' => ['welcomeOnboardingOutcome' => 'usage']]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => new AmeliaConnectionStub(),
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(
            [
                'welcomeOnboardingSkipped' => true,
                'welcomeOnboardingSkippedUsage' => true,
            ],
            $result['features']
        );
        $this->assertArrayNotHasKey('welcomeOnboardingCompleted', $result['features']);
    }

    public function testWelcomeOnboardingOutcomeOmittedWhenUnset(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(['coupons' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('welcomeOnboardingCompleted', $result['features']);
        $this->assertArrayNotHasKey('welcomeOnboardingSkipped', $result['features']);
        $this->assertSame(['coupons' => false], $result['features']);
    }

    protected function tearDown(): void
    {
        AmeliaFeatureTelemetry::overrideBookingFormRatingsDetector(null);
        parent::tearDown();
    }

    /**
     * @param array<string, bool> $features
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>> $fetchQueue
     * @return array{features: array<string, bool>, feature_metrics: array<string, array{usage_count: int}>}
     */
    private function collectRatings(array $features, array $settings, array $fetchQueue, ?bool $bookingFormRatings = true): array
    {
        AmeliaFeatureTelemetry::overrideBookingFormRatingsDetector(
            $bookingFormRatings === null ? null : static function () use ($bookingFormRatings): bool {
                return $bookingFormRatings;
            }
        );

        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue($fetchQueue);

        return AmeliaFeatureTelemetry::collect(
            new AmeliaSettingsServiceStub($features, $settings),
            new AmeliaContainerStub(['app.connection' => $connection])
        );
    }

    public function testRatingsReviewsOmittedWhenFeatureDisabled(): void
    {
        $connection = new AmeliaConnectionStub();
        AmeliaFeatureTelemetry::overrideBookingFormRatingsDetector(static function (): bool {
            return true;
        });
        $settings = new AmeliaSettingsServiceStub(
            ['ratingsReviews' => false],
            ['reviews' => ['rateWhat' => 'all', 'scope' => ['employees' => true, 'appointments' => true]]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame([], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
        foreach ($connection->queries as $query) {
            $this->assertStringNotContainsString('wp_amelia_reviews', $query);
        }
    }

    public function testRatingsReviewsReportsTargetsBookingFormsAndApprovedReviewCount(): void
    {
        // groupBooking + multipleLocations checks run before the approved reviews count.
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'all', 'scope' => ['employees' => true, 'appointments' => true]]],
            [['found' => 0], ['found' => 0], ['cnt' => '3']]
        );

        $this->assertSame(
            [
                'ratingsReviews' => true,
                'ratingsReviewsEmployees' => true,
                'ratingsReviewsServices' => true,
                'ratingsReviewsOnBookingForms' => true,
            ],
            $result['features']
        );
        $this->assertSame(['ratingsReviews' => ['usage_count' => 3]], $result['feature_metrics']);
    }

    public function testApprovedReviewsCountQueryOnlyCountsApprovedRatedReviews(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 0], ['cnt' => 3]]);
        AmeliaFeatureTelemetry::collect(
            new AmeliaSettingsServiceStub(['ratingsReviews' => true]),
            new AmeliaContainerStub(['app.connection' => $connection])
        );

        $this->assertStringContainsString('wp_amelia_reviews', $connection->queries[2]);
        $this->assertStringContainsString("status = 'approved'", $connection->queries[2]);
        $this->assertStringContainsString('rating > 0', $connection->queries[2]);
    }

    public function testRatingsReviewsWithoutApprovedReviewsIsIdleButHelperFlagsStayTrue(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'all', 'scope' => ['employees' => true, 'appointments' => true]]],
            [['found' => 0], ['found' => 0], ['cnt' => 0]]
        );

        $this->assertSame(
            [
                'ratingsReviews' => false,
                'ratingsReviewsEmployees' => true,
                'ratingsReviewsServices' => true,
                'ratingsReviewsOnBookingForms' => true,
            ],
            $result['features']
        );
        $this->assertSame(['ratingsReviews' => ['usage_count' => 0]], $result['feature_metrics']);
    }

    public function testRatingsReviewsEmployeesRatedOnly(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'employees', 'scope' => ['employees' => false, 'appointments' => true]]],
            [['found' => 0], ['found' => 0], ['cnt' => 0]]
        );

        $this->assertSame(
            [
                'ratingsReviews' => false,
                'ratingsReviewsEmployees' => true,
                'ratingsReviewsOnBookingForms' => true,
            ],
            $result['features']
        );
    }

    public function testRatingsReviewsAppointmentsRatesServicesOnly(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'appointments']],
            [['found' => 0], ['found' => 0], ['cnt' => 2]]
        );

        $this->assertArrayNotHasKey('ratingsReviewsEmployees', $result['features']);
        $this->assertTrue($result['features']['ratingsReviewsServices']);
        $this->assertTrue($result['features']['ratingsReviewsOnBookingForms']);
    }

    public function testRatingsReviewsAllWithEmptyScopeRatesNothing(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'all', 'scope' => ['employees' => false, 'appointments' => false]]],
            [['found' => 0], ['found' => 0], ['cnt' => 1]]
        );

        $this->assertSame(['ratingsReviews' => true], $result['features']);
        $this->assertSame(['ratingsReviews' => ['usage_count' => 1]], $result['feature_metrics']);
    }

    public function testRatingsReviewsRateWhatNoneReportsOnlyTheFeature(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'none']],
            [['found' => 0], ['found' => 0], ['cnt' => 4]]
        );

        $this->assertSame(['ratingsReviews' => true], $result['features']);
        $this->assertSame(['ratingsReviews' => ['usage_count' => 4]], $result['feature_metrics']);
    }

    public function testRatingsReviewsOnBookingFormsOmittedWhenAmeliaHasNoBookingFormRatings(): void
    {
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'all', 'scope' => ['employees' => true, 'appointments' => true]]],
            [['found' => 0], ['found' => 0], ['cnt' => 5]],
            false
        );

        $this->assertSame(
            [
                'ratingsReviews' => true,
                'ratingsReviewsEmployees' => true,
                'ratingsReviewsServices' => true,
            ],
            $result['features']
        );
    }

    public function testBookingFormRatingsMarkerIsAbsentWithoutAmr2187Code(): void
    {
        // No ReviewApplicationService::getPublicRatingTargets() in this process: real detection reports "absent".
        $this->assertFalse(
            method_exists(
                'AmeliaBooking\\Application\\Services\\Review\\ReviewApplicationService',
                'getPublicRatingTargets'
            )
        );

        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'employees']],
            [['found' => 0], ['found' => 0], ['cnt' => 1]],
            null
        );

        $this->assertSame(
            ['ratingsReviews' => true, 'ratingsReviewsEmployees' => true],
            $result['features']
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBookingFormRatingsMarkerIsPresentWithAmr2187Code(): void
    {
        eval(
            'namespace AmeliaBooking\\Application\\Services\\Review;'
            . ' class ReviewApplicationService { public function getPublicRatingTargets(): array { return []; } }'
        );

        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            ['reviews' => ['rateWhat' => 'employees']],
            [['found' => 0], ['found' => 0], ['cnt' => 1]],
            null
        );

        $this->assertSame(
            [
                'ratingsReviews' => true,
                'ratingsReviewsEmployees' => true,
                'ratingsReviewsOnBookingForms' => true,
            ],
            $result['features']
        );
    }

    public function testRatingsReviewsOnBookingFormsOmittedWhenEveryRatingSwitchIsOff(): void
    {
        $off = ['options' => ['rating' => ['visibility' => false]]];
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            [
                'reviews' => ['rateWhat' => 'employees'],
                'customizedData' => [
                    'sbsNew' => ['initStep' => $off, 'serviceStep' => $off, 'employeeStep' => $off],
                    'cbf' => ['categoryItemsList' => $off, 'categoryService' => $off, 'categoryPackage' => $off],
                ],
            ],
            [['found' => 0], ['found' => 0], ['cnt' => 5]]
        );

        $this->assertSame(
            ['ratingsReviews' => true, 'ratingsReviewsEmployees' => true],
            $result['features']
        );
    }

    public function testRatingsReviewsOnBookingFormsWhenOneFormShowsRatings(): void
    {
        $off = ['options' => ['rating' => ['visibility' => false]]];
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            [
                'reviews' => ['rateWhat' => 'employees'],
                'customizedData' => [
                    'sbsNew' => ['initStep' => $off, 'serviceStep' => $off, 'employeeStep' => $off],
                    'cbf' => [
                        'categoryItemsList' => $off,
                        'categoryService' => ['options' => ['rating' => ['visibility' => true]]],
                        'categoryPackage' => $off,
                    ],
                ],
            ],
            [['found' => 0], ['found' => 0], ['cnt' => 5]]
        );

        $this->assertTrue($result['features']['ratingsReviewsOnBookingForms']);
    }

    public function testRatingsReviewsOnBookingFormsDefaultsToOnForNeverCustomizedForms(): void
    {
        // AMR-2187 defaults options.rating.visibility to true: customizedData without the key shows ratings.
        $untouched = ['options' => ['someOtherOption' => ['visibility' => false]]];
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            [
                'reviews' => ['rateWhat' => 'appointments'],
                'customizedData' => ['sbsNew' => ['initStep' => $untouched], 'cbf' => []],
            ],
            [['found' => 0], ['found' => 0], ['cnt' => 0]]
        );

        $this->assertTrue($result['features']['ratingsReviewsOnBookingForms']);
    }

    public function testRatingsReviewsOnBookingFormsExplicitSwitchBeatsTheDefault(): void
    {
        $off = ['options' => ['rating' => ['visibility' => false]]];
        $result = $this->collectRatings(
            ['ratingsReviews' => true],
            [
                'reviews' => ['rateWhat' => 'appointments'],
                'customizedData' => [
                    'sbsNew' => ['initStep' => $off, 'serviceStep' => $off, 'employeeStep' => $off],
                    'cbf' => ['categoryItemsList' => $off, 'categoryService' => $off, 'categoryPackage' => $off],
                ],
            ],
            [['found' => 0], ['found' => 0], ['cnt' => 0]]
        );

        $this->assertArrayNotHasKey('ratingsReviewsOnBookingForms', $result['features']);
        $this->assertTrue($result['features']['ratingsReviewsServices']);
    }

    public function testRatingsReviewsCountFailureReportsZero(): void
    {
        AmeliaFeatureTelemetry::overrideBookingFormRatingsDetector(static function (): bool {
            return false;
        });
        $connection = new class {
            public function prepare(string $sql)
            {
                if (strpos($sql, 'wp_amelia_reviews') !== false) {
                    throw new \RuntimeException('Table does not exist');
                }

                return new class {
                    public function execute(array $params = []): bool
                    {
                        return true;
                    }

                    /** @return array<string, mixed> */
                    public function fetch(): array
                    {
                        return ['found' => 0];
                    }

                    /** @return list<array<string, mixed>> */
                    public function fetchAll(): array
                    {
                        return [];
                    }
                };
            }
        };
        $settings = new AmeliaSettingsServiceStub(['ratingsReviews' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['ratingsReviews' => false], $result['features']);
        $this->assertSame(['ratingsReviews' => ['usage_count' => 0]], $result['feature_metrics']);
    }

    /**
     * @param array<string, bool> $features
     * @param list<array<string, mixed>> $fetchQueue
     * @return array{connection: AmeliaConnectionStub, result: array{features: array<string, bool>, feature_metrics: array<string, array{usage_count: int}>}}
     */
    private function collectWithQueue(array $features, array $fetchQueue): array
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue($fetchQueue);

        $result = AmeliaFeatureTelemetry::collect(
            new AmeliaSettingsServiceStub($features),
            new AmeliaContainerStub(['app.connection' => $connection])
        );

        return ['connection' => $connection, 'result' => $result];
    }

    /**
     * @return object
     */
    private function connectionFailingOn(string $table)
    {
        return new class ($table) {
            /** @var string */
            private $table;

            public function __construct(string $table)
            {
                $this->table = $table;
            }

            public function prepare(string $sql)
            {
                if (strpos($sql, $this->table) !== false) {
                    throw new \RuntimeException('Unknown column');
                }

                return new class {
                    public function execute(array $params = []): bool
                    {
                        return true;
                    }

                    /** @return array<string, mixed> */
                    public function fetch(): array
                    {
                        return ['found' => 0];
                    }

                    /** @return list<array<string, mixed>> */
                    public function fetchAll(): array
                    {
                        return [];
                    }
                };
            }
        };
    }

    public function testAppointmentTagsOmittedWhenFeatureDisabled(): void
    {
        $collected = $this->collectWithQueue(['appointmentTags' => false], [['found' => 0], ['found' => 0], ['cnt' => 4]]);

        $this->assertSame([], $collected['result']['features']);
        $this->assertSame([], $collected['result']['feature_metrics']);
        foreach ($collected['connection']->queries as $query) {
            $this->assertStringNotContainsString('wp_amelia_tags_to_entities', $query);
        }
    }

    public function testAppointmentTagsReportsTaggedAppointmentCount(): void
    {
        $collected = $this->collectWithQueue(['appointmentTags' => true], [['found' => 0], ['found' => 0], ['cnt' => '4']]);

        $this->assertSame(['appointmentTags' => true], $collected['result']['features']);
        $this->assertSame(['appointmentTags' => ['usage_count' => 4]], $collected['result']['feature_metrics']);

        $query = $collected['connection']->queries[2];
        $this->assertStringContainsString('COUNT(DISTINCT entityId)', $query);
        $this->assertStringContainsString('wp_amelia_tags_to_entities', $query);
        $this->assertStringContainsString("entityType = 'appointment'", $query);
    }

    public function testAppointmentTagsIdleWithoutTaggedAppointments(): void
    {
        $collected = $this->collectWithQueue(['appointmentTags' => true], [['found' => 0], ['found' => 0], ['cnt' => 0]]);

        $this->assertSame(['appointmentTags' => false], $collected['result']['features']);
        $this->assertSame(['appointmentTags' => ['usage_count' => 0]], $collected['result']['feature_metrics']);
    }

    public function testAppointmentTagsCountFailureReportsZero(): void
    {
        $result = AmeliaFeatureTelemetry::collect(
            new AmeliaSettingsServiceStub(['appointmentTags' => true]),
            new AmeliaContainerStub(['app.connection' => $this->connectionFailingOn('wp_amelia_tags_to_entities')])
        );

        $this->assertSame(['appointmentTags' => false], $result['features']);
        $this->assertSame(['appointmentTags' => ['usage_count' => 0]], $result['feature_metrics']);
    }

    public function testBookingForAnotherPersonOmittedWhenFeatureDisabled(): void
    {
        $collected = $this->collectWithQueue(['bookingForAnotherPerson' => false], [['found' => 0], ['found' => 0], ['cnt' => 7]]);

        $this->assertSame([], $collected['result']['features']);
        $this->assertSame([], $collected['result']['feature_metrics']);
        foreach ($collected['connection']->queries as $query) {
            $this->assertStringNotContainsString('bookedById', $query);
        }
    }

    public function testBookingForAnotherPersonReportsBookingCount(): void
    {
        $collected = $this->collectWithQueue(['bookingForAnotherPerson' => true], [['found' => 0], ['found' => 0], ['cnt' => '7']]);

        $this->assertSame(['bookingForAnotherPerson' => true], $collected['result']['features']);
        $this->assertSame(['bookingForAnotherPerson' => ['usage_count' => 7]], $collected['result']['feature_metrics']);

        $query = $collected['connection']->queries[2];
        $this->assertStringContainsString(
            'wp_amelia_customer_bookings WHERE bookedById IS NOT NULL AND packageCustomerServiceId IS NULL',
            $query
        );
        $this->assertStringContainsString('wp_amelia_packages_to_customers WHERE bookedById IS NOT NULL', $query);
    }

    public function testBookingForAnotherPersonIdleWithoutBookings(): void
    {
        $collected = $this->collectWithQueue(['bookingForAnotherPerson' => true], [['found' => 0], ['found' => 0], ['cnt' => 0]]);

        $this->assertSame(['bookingForAnotherPerson' => false], $collected['result']['features']);
        $this->assertSame(['bookingForAnotherPerson' => ['usage_count' => 0]], $collected['result']['feature_metrics']);
    }

    public function testBookingForAnotherPersonCountFailureReportsZero(): void
    {
        $result = AmeliaFeatureTelemetry::collect(
            new AmeliaSettingsServiceStub(['bookingForAnotherPerson' => true]),
            new AmeliaContainerStub(['app.connection' => $this->connectionFailingOn('bookedById')])
        );

        $this->assertSame(['bookingForAnotherPerson' => false], $result['features']);
        $this->assertSame(['bookingForAnotherPerson' => ['usage_count' => 0]], $result['feature_metrics']);
    }

    public function testSmtpOmittedWhenMailServiceIsNotSmtp(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(
            ['coupons' => true],
            [
                'notifications' => [
                    'mailService' => 'wp_mail',
                    'smtpHost' => 'smtp.example.com',
                    'smtpPort' => '587',
                    'smtpUsername' => 'user@example.com',
                    'smtpPassword' => 'secret',
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('smtp', $result['features']);
        $this->assertSame(['coupons' => false], $result['features']);
    }

    public function testSmtpOmittedWhenSmtpCredentialsAreMissing(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(
            ['coupons' => true],
            [
                'notifications' => [
                    'mailService' => 'smtp',
                    'smtpHost' => 'smtp.example.com',
                    'smtpPort' => '587',
                    'smtpUsername' => 'user@example.com',
                    'smtpPassword' => '',
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('smtp', $result['features']);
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
        // groupBooking + multipleLocations, then one batched payment-gateway count query.
        $connection->setFetchQueue([
            ['found' => 0],
            ['found' => 0],
        ]);
        $connection->setFetchAllResult([
            ['gateway' => 'onSite', 'cnt' => 4],
        ]);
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
        $this->assertStringContainsString('GROUP BY gateway', $connection->queries[2]);
        $this->assertStringContainsString("'onSite'", $connection->queries[2]);
    }

    public function testPayPalUsesAmeliaGatewayCode(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $connection->setFetchAllResult([['gateway' => 'payPal', 'cnt' => 3]]);
        $settings = new AmeliaSettingsServiceStub(
            ['payPal' => true],
            [
                'payments' => [
                    'payPal' => [
                        'enabled' => true,
                        'sandboxMode' => true,
                        'testApiClientId' => 'client',
                        'testApiSecret' => 'secret',
                    ],
                ],
            ]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['payPal' => true], $result['features']);
        $this->assertSame(
            ['payPal' => ['usage_count' => 3]],
            $result['feature_metrics']
        );
        $this->assertArrayNotHasKey('paypal', $result['features']);
    }

    public function testOnSiteMetricsKeptWhenSettingDisabledButHasHistory(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0], ['found' => 0]]);
        $connection->setFetchAllResult([
            ['gateway' => 'onSite', 'cnt' => 6],
        ]);
        $settings = new AmeliaSettingsServiceStub(
            [],
            ['payments' => ['onSite' => false]]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('onSite', $result['features']);
        $this->assertSame(
            ['onSite' => ['usage_count' => 6]],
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

    public function testWaitingListAppointmentsInUseWhenServiceHasWaitingListEnabled(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(['waitingListAppointments' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['waitingListAppointments' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_services', $connection->queries[0]);
        $this->assertStringContainsString('settings REGEXP', $connection->queries[0]);
        $this->assertStringContainsString('"waitingList":', $connection->queries[0]);
    }

    public function testWaitingListInUseWhenEventHasWaitingListEnabled(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(['waitingList' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['waitingList' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_events', $connection->queries[0]);
        $this->assertStringContainsString('settings REGEXP', $connection->queries[0]);
    }

    public function testTimezonesInUseWhenProviderHasNonDefaultTimezone(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 1]]);
        $settings = new AmeliaSettingsServiceStub(
            ['timezones' => true],
            ['wordpress' => ['timeZoneString' => 'Europe/Belgrade']]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['timezones' => true], $result['features']);
        $this->assertStringContainsString('wp_amelia_users', $connection->queries[0]);
        $this->assertStringContainsString("type = 'provider'", $connection->queries[0]);
        $this->assertStringContainsString('timeZone != :defaultTimeZone', $connection->queries[0]);
    }

    public function testTimezonesNotInUseWhenProviderOnlyHasDefaultTimezone(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchQueue([['found' => 0]]);
        $settings = new AmeliaSettingsServiceStub(
            ['timezones' => true],
            ['wordpress' => ['timeZoneString' => 'Europe/Belgrade']]
        );
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(['timezones' => false], $result['features']);
        $this->assertStringContainsString('timeZone != :defaultTimeZone', $connection->queries[0]);
    }

    public function testCustomPricingSubgroupsReportedWhenFeatureEnabled(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchAllResult([
            [
                'customPricing' => json_encode([
                    'enabled' => 'duration',
                    'durations' => ['7200' => ['price' => 120, 'rules' => []]],
                    'persons' => [],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
            [
                'customPricing' => json_encode([
                    'enabled' => 'person',
                    'durations' => [],
                    'persons' => ['2' => ['price' => 80, 'rules' => []]],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
            [
                'customPricing' => json_encode([
                    'enabled' => 'period',
                    'durations' => [],
                    'persons' => [],
                    'periods' => [
                        'default' => [['days' => [1, 2], 'ranges' => []]],
                        'custom' => [],
                    ],
                ]),
            ],
        ]);
        $settings = new AmeliaSettingsServiceStub(['customPricing' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(
            [
                'customPricingByDuration' => true,
                'customPricingByNumberOfPeople' => true,
                'customPricingByDateAndTime' => true,
            ],
            $result['features']
        );
        $this->assertStringContainsString('wp_amelia_services', $connection->queries[0]);
        $this->assertStringContainsString('customPricing IS NOT NULL', $connection->queries[0]);
    }

    public function testCustomPricingSubgroupsFalseWhenEnabledTypeHasNoConfiguredRules(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchAllResult([
            [
                'customPricing' => json_encode([
                    'enabled' => 'duration',
                    'durations' => [],
                    'persons' => [],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
            [
                'customPricing' => json_encode([
                    'enabled' => 'person',
                    'durations' => [],
                    'persons' => [],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
            [
                'customPricing' => json_encode([
                    'enabled' => 'period',
                    'durations' => [],
                    'persons' => [],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
        ]);
        $settings = new AmeliaSettingsServiceStub(['customPricing' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertSame(
            [
                'customPricingByDuration' => false,
                'customPricingByNumberOfPeople' => false,
                'customPricingByDateAndTime' => false,
            ],
            $result['features']
        );
    }

    public function testCustomPricingSubgroupsOmittedWhenFeatureDisabled(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchAllResult([
            [
                'customPricing' => json_encode([
                    'enabled' => 'duration',
                    'durations' => ['7200' => ['price' => 120, 'rules' => []]],
                    'persons' => [],
                    'periods' => ['default' => [], 'custom' => []],
                ]),
            ],
        ]);
        $settings = new AmeliaSettingsServiceStub(['customPricing' => false]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertArrayNotHasKey('customPricingByDuration', $result['features']);
        $this->assertArrayNotHasKey('customPricingByNumberOfPeople', $result['features']);
        $this->assertArrayNotHasKey('customPricingByDateAndTime', $result['features']);
        foreach ($connection->queries as $query) {
            $this->assertStringNotContainsString('customPricing IS NOT NULL', $query);
        }
    }

    public function testCustomPricingByDateAndTimeDetectsSpecificDateRules(): void
    {
        $connection = new AmeliaConnectionStub();
        $connection->setFetchAllResult([
            [
                'customPricing' => json_encode([
                    'enabled' => 'period',
                    'durations' => [],
                    'persons' => [],
                    'periods' => [
                        'default' => [],
                        'custom' => [
                            [
                                'dates' => ['start' => '2026-01-01', 'end' => '2026-01-31'],
                                'ranges' => [],
                            ],
                        ],
                    ],
                ]),
            ],
        ]);
        $settings = new AmeliaSettingsServiceStub(['customPricing' => true]);
        $container = new AmeliaContainerStub([
            'app.connection' => $connection,
        ]);

        $result = AmeliaFeatureTelemetry::collect($settings, $container);

        $this->assertTrue($result['features']['customPricingByDateAndTime']);
        $this->assertFalse($result['features']['customPricingByDuration']);
        $this->assertFalse($result['features']['customPricingByNumberOfPeople']);
    }
}
