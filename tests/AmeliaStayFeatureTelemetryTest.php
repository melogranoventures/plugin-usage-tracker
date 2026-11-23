<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\Plugin\AmeliaStayFeatureTelemetry;
use PHPUnit\Framework\TestCase;

class AmeliaStayFeatureTelemetryTest extends TestCase
{
    private bool $wpdbMocked = false;

    private bool $wpdbExistedBeforeMock = false;

    /** @var mixed */
    private $wpdbBeforeMock;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        delete_option('ameliastay_demo');
    }

    protected function tearDown(): void
    {
        $this->restoreGlobalWwpdb();
        delete_option('ameliastay_demo');
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testReturnsEmptyArraysWhenWpdbUnavailable(): void
    {
        $this->mockGlobalWwpdb(null);

        $result = AmeliaStayFeatureTelemetry::collect();

        $this->assertSame(['features' => [], 'feature_metrics' => []], $result);
    }

    public function testEnabledAndConfiguredGatewaysReportTrueWithTransactionCounts(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_live_123',
                    'stripe_account_id' => 'acct_123',
                    'stripe_access_token' => 'enc_stripe',
                    'stripe_livemode' => 1,
                    'paypal_enabled' => 1,
                    'paypal_merchant_id' => 'merchant_1',
                    'paypal_refresh_token' => 'enc_paypal',
                    'paypal_livemode' => 1,
                    'square_enabled' => 1,
                    'square_merchant_id' => 'sq_m_1',
                    'square_location_id' => 'sq_loc_1',
                    'square_access_token' => 'enc_sq_access',
                    'square_refresh_token' => 'enc_sq_refresh',
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '14'],
                ['gateway' => 'paypal', 'cnt' => '3'],
                ['gateway' => 'square', 'cnt' => '7'],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'stripe' => true,
                'payPal' => true,
                'square' => true,
            ],
            $result['features']
        );
        $this->assertSame(
            [
                'stripe' => ['usage_count' => 14],
                'payPal' => ['usage_count' => 3],
                'square' => ['usage_count' => 7],
            ],
            $result['feature_metrics']
        );
    }

    public function testEnabledGatewayWithoutCredentialsReportsFalse(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_test',
                    'stripe_account_id' => 'invalid_acct',
                    'stripe_access_token' => 'enc',
                    'stripe_livemode' => 0,
                    'paypal_enabled' => 1,
                    'paypal_merchant_id' => '',
                    'paypal_refresh_token' => 'enc',
                    'paypal_livemode' => 0,
                    'square_enabled' => 1,
                    'square_merchant_id' => 'sq_m',
                    'square_location_id' => '',
                    'square_access_token' => 'enc',
                    'square_refresh_token' => 'enc',
                ],
            ],
            []
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'stripe' => false,
                'payPal' => false,
                'square' => false,
            ],
            $result['features']
        );
        $this->assertSame(
            [
                'stripe' => ['usage_count' => 0],
                'payPal' => ['usage_count' => 0],
                'square' => ['usage_count' => 0],
            ],
            $result['feature_metrics']
        );
    }

    public function testDisabledWithZeroUsageIsOmittedAndDisabledWithHistoryEmitsMetricsOnly(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 0,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '5'],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame([], $result['features']);
        $this->assertSame(['stripe' => ['usage_count' => 5]], $result['feature_metrics']);
    }

    public function testMultiPropertyAggregationMarksGatewayConfiguredIfAnyActivePropertyIsConfigured(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => '',
                    'stripe_account_id' => '',
                    'stripe_access_token' => '',
                    'stripe_livemode' => null,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
                [
                    'id' => 2,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_live_2',
                    'stripe_account_id' => 'acct_2',
                    'stripe_access_token' => 'enc_2',
                    'stripe_livemode' => 1,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '2'],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['stripe' => true], $result['features']);
        $this->assertSame(['stripe' => ['usage_count' => 2]], $result['feature_metrics']);
    }

    public function testExcludesDemoPropertyFromAllPropertyQueriesAndSkipsGlobalTablesWhenOnlyDemoExists(): void
    {
        update_option('ameliastay_demo', ['property_id' => 99]);

        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 99,
                    'overbooking_percent' => '10.00',
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_demo',
                    'stripe_account_id' => 'acct_demo',
                    'stripe_access_token' => 'enc_demo',
                    'stripe_livemode' => 0,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '10', 'property_id' => 99],
            ],
            null,
            null,
            [
                ['kind' => 'tax', 'is_inclusive' => 1, 'is_compound' => 1, 'property_id' => 99],
                ['kind' => 'fee', 'is_inclusive' => 0, 'is_compound' => 0, 'property_id' => 99],
            ],
            null,
            [
                'ical_feeds' => [['provider' => 'airbnb', 'property_id' => 99]],
                'coupons' => [['present' => 1]],
                'amenities' => [['present' => 1]],
                'rate_plans' => [['present' => 1, 'property_id' => 99]],
                'restrictions' => [['present' => 1, 'property_id' => 99]],
                'cancellation_policies' => [['present' => 1, 'property_id' => 99]],
                'invoices' => [['present' => 1, 'property_id' => 99]],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['features' => [], 'feature_metrics' => []], $result);
        $this->assertCount(8, $wpdb->queries);
        foreach ($wpdb->queries as $query) {
            $this->assertStringContainsString('!= 99', $query);
            $this->assertStringNotContainsString('amst_coupons', $query);
            $this->assertStringNotContainsString('amst_amenities', $query);
        }
    }

    public function testDatabaseExceptionReturnsEmptyArrays(): void
    {
        $wpdb = new class () {
            public string $prefix = 'wp_';

            public function get_results(string $query, $output = null): array
            {
                throw new \RuntimeException('DB failure');
            }
        };

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['features' => [], 'feature_metrics' => []], $result);
    }

    public function testPaymentQueryErrorWithEmptyArrayOmitsUsageMetricsInsteadOfReportingZero(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_live_123',
                    'stripe_account_id' => 'acct_123',
                    'stripe_access_token' => 'enc_stripe',
                    'stripe_livemode' => 1,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [],
            null,
            'Table wp_amst_payments does not exist'
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['stripe' => true], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
    }

    public function testPropertyQueryErrorWithEmptyArrayOmitsFeatureFlags(): void
    {
        $wpdb = $this->createWpdbMock(
            [],
            [],
            'Table wp_amst_properties does not exist',
            null
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['features' => [], 'feature_metrics' => []], $result);
    }

    public function testPropertyQueryErrorStillPreservesSucceededPaymentHistory(): void
    {
        $wpdb = $this->createWpdbMock(
            [],
            [
                ['gateway' => 'stripe', 'cnt' => '5'],
            ],
            'Table wp_amst_properties does not exist',
            null
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame([], $result['features']);
        $this->assertSame(['stripe' => ['usage_count' => 5]], $result['feature_metrics']);
    }

    public function testCollectsActiveTaxesFeesInclusiveExclusiveAndCompoundFlags(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_live_1',
                    'stripe_account_id' => 'acct_1',
                    'stripe_access_token' => 'enc_1',
                    'stripe_livemode' => 1,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '4'],
            ],
            null,
            null,
            [
                ['kind' => 'tax', 'is_inclusive' => 1, 'is_compound' => 0],
                ['kind' => 'tax', 'is_inclusive' => 0, 'is_compound' => 1],
                ['kind' => 'fee', 'is_inclusive' => 0, 'is_compound' => 0],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'stripe' => true,
                'taxes' => true,
                'taxInclusive' => true,
                'taxExclusive' => true,
                'taxCompound' => true,
                'fees' => true,
            ],
            $result['features']
        );
        $this->assertSame(['stripe' => ['usage_count' => 4]], $result['feature_metrics']);
    }

    public function testSimpleExclusiveTaxEmitsOnlyTaxesAndTaxExclusive(): void
    {
        $wpdb = $this->createWpdbMock(
            [],
            [],
            null,
            null,
            [
                ['kind' => 'tax', 'is_inclusive' => 0, 'is_compound' => 0],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'taxes' => true,
                'taxExclusive' => true,
            ],
            $result['features']
        );
        $this->assertSame([], $result['feature_metrics']);
    }

    public function testChargeRulesQueryErrorOmitsTaxFlagsWhilePreservingPaymentTelemetry(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'stripe_enabled' => 1,
                    'stripe_publishable_key' => 'pk_live_1',
                    'stripe_account_id' => 'acct_1',
                    'stripe_access_token' => 'enc_1',
                    'stripe_livemode' => 1,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [
                ['gateway' => 'stripe', 'cnt' => '2'],
            ],
            null,
            null,
            [],
            'Table wp_amst_charge_rules does not exist'
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['stripe' => true], $result['features']);
        $this->assertSame(['stripe' => ['usage_count' => 2]], $result['feature_metrics']);
    }

    public function testCollectsIcalProvidersOverbookingAndProPricingFeatures(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'overbooking_percent' => '5.00',
                    'stripe_enabled' => 0,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [],
            null,
            null,
            [],
            null,
            [
                'ical_feeds' => [
                    ['provider' => 'booking_com'],
                    ['provider' => 'airbnb'],
                    ['provider' => 'vrbo'],
                    ['provider' => 'other'],
                ],
                'coupons' => [['present' => 1]],
                'amenities' => [['present' => 1]],
                'rate_plans' => [['present' => 1]],
                'restrictions' => [['present' => 1]],
                'cancellation_policies' => [['present' => 1]],
                'invoices' => [['present' => 1]],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'overbooking' => true,
                'icalBookingCom' => true,
                'icalAirbnb' => true,
                'icalVrbo' => true,
                'icalOther' => true,
                'coupons' => true,
                'customAmenities' => true,
                'derivedRatePlans' => true,
                'restrictions' => true,
                'cancellationPolicies' => true,
                'invoices' => true,
            ],
            $result['features']
        );
        $this->assertSame([], $result['feature_metrics']);
    }

    public function testExtraTableErrorsDoNotBreakOtherFeatures(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                [
                    'id' => 1,
                    'overbooking_percent' => '0.00',
                    'stripe_enabled' => 0,
                    'paypal_enabled' => 0,
                    'square_enabled' => 0,
                ],
            ],
            [],
            null,
            null,
            [],
            null,
            [
                'ical_feeds' => [['provider' => 'booking_com']],
                'coupons' => [['present' => 1]],
                'invoices' => [['present' => 1]],
            ],
            [
                'ical_feeds' => 'Table wp_amst_ical_feeds missing',
                'invoices' => 'Table wp_amst_invoices missing',
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['coupons' => true], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
    }

    /**
     * @param list<array<string, mixed>> $properties
     * @param list<array<string, mixed>> $payments
     * @param list<array<string, mixed>> $chargeRules
     * @param array<string, list<array<string, mixed>>> $extraTables
     * @param array<string, string> $extraErrors
     */
    private function createWpdbMock(
        array $properties,
        array $payments,
        ?string $propertiesError = null,
        ?string $paymentsError = null,
        array $chargeRules = [],
        ?string $chargeRulesError = null,
        array $extraTables = [],
        array $extraErrors = []
    ): object {
        return new class (
            $properties,
            $payments,
            $propertiesError,
            $paymentsError,
            $chargeRules,
            $chargeRulesError,
            $extraTables,
            $extraErrors
        ) {
            public string $prefix = 'wp_';

            public string $last_error = '';

            /** @var list<string> */
            public array $queries = [];

            /** @var list<array<string, mixed>> */
            private array $properties;

            /** @var list<array<string, mixed>> */
            private array $payments;

            private ?string $propertiesError;

            private ?string $paymentsError;

            /** @var list<array<string, mixed>> */
            private array $chargeRules;

            private ?string $chargeRulesError;

            /** @var array<string, list<array<string, mixed>>> */
            private array $extraTables;

            /** @var array<string, string> */
            private array $extraErrors;

            /**
             * @param list<array<string, mixed>> $properties
             * @param list<array<string, mixed>> $payments
             * @param list<array<string, mixed>> $chargeRules
             * @param array<string, list<array<string, mixed>>> $extraTables
             * @param array<string, string> $extraErrors
             */
            public function __construct(
                array $properties,
                array $payments,
                ?string $propertiesError,
                ?string $paymentsError,
                array $chargeRules,
                ?string $chargeRulesError,
                array $extraTables,
                array $extraErrors
            ) {
                $this->properties = $properties;
                $this->payments = $payments;
                $this->propertiesError = $propertiesError;
                $this->paymentsError = $paymentsError;
                $this->chargeRules = $chargeRules;
                $this->chargeRulesError = $chargeRulesError;
                $this->extraTables = $extraTables;
                $this->extraErrors = $extraErrors;
            }

            public function prepare(string $query, ...$args): string
            {
                $index = 0;

                return (string) preg_replace_callback(
                    '/%d/',
                    static function () use ($args, &$index): string {
                        $value = $args[$index] ?? 0;
                        $index++;

                        return (string) (int) $value;
                    },
                    $query
                );
            }

            /**
             * @return list<array<string, mixed>>
             */
            public function get_results(string $query, $output = null): array
            {
                $this->last_error = '';
                $this->queries[] = $query;

                if (strpos($query, 'amst_charge_rules') !== false) {
                    if ($this->chargeRulesError !== null) {
                        $this->last_error = $this->chargeRulesError;

                        return [];
                    }

                    return $this->filterExcludedProperty($this->chargeRules, $query, 'p\.id');
                }

                foreach (
                    [
                        'ical_feeds' => 'amst_ical_feeds',
                        'coupons' => 'amst_coupons',
                        'amenities' => 'amst_amenities',
                        'rate_plans' => 'amst_rate_plans',
                        'restrictions' => 'amst_restrictions',
                        'cancellation_policies' => 'amst_cancellation_policies',
                        'invoices' => 'amst_invoices',
                    ] as $tableKey => $tableToken
                ) {
                    if (strpos($query, $tableToken) !== false) {
                        if (isset($this->extraErrors[$tableKey])) {
                            $this->last_error = $this->extraErrors[$tableKey];

                            return [];
                        }

                        return $this->filterExcludedProperty(
                            $this->extraTables[$tableKey] ?? [],
                            $query,
                            'p\.id'
                        );
                    }
                }

                if (strpos($query, 'amst_properties') !== false) {
                    if ($this->propertiesError !== null) {
                        $this->last_error = $this->propertiesError;

                        return [];
                    }

                    if (preg_match('/id != (\d+)/', $query, $matches) === 1) {
                        $excluded = (int) $matches[1];

                        return array_values(array_filter(
                            $this->properties,
                            static function (array $row) use ($excluded): bool {
                                return (int) ($row['id'] ?? 0) !== $excluded;
                            }
                        ));
                    }

                    return $this->properties;
                }

                if (strpos($query, 'amst_payments') !== false) {
                    if ($this->paymentsError !== null) {
                        $this->last_error = $this->paymentsError;

                        return [];
                    }

                    return $this->filterExcludedProperty($this->payments, $query, 'property_id');
                }

                return [];
            }

            /**
             * @param list<array<string, mixed>> $rows
             * @return list<array<string, mixed>>
             */
            private function filterExcludedProperty(array $rows, string $query, string $columnPattern): array
            {
                if (preg_match('/' . $columnPattern . ' != (\d+)/', $query, $matches) === 1) {
                    $excluded = (int) $matches[1];

                    return array_values(array_filter(
                        $rows,
                        static function (array $row) use ($excluded): bool {
                            return !isset($row['property_id']) || (int) $row['property_id'] !== $excluded;
                        }
                    ));
                }

                return $rows;
            }
        };
    }

    /**
     * @param mixed $wpdb
     */
    private function mockGlobalWwpdb($wpdb): void
    {
        $this->wpdbExistedBeforeMock = array_key_exists('wpdb', $GLOBALS);
        $this->wpdbBeforeMock = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = $wpdb;
        $this->wpdbMocked = true;
    }

    private function restoreGlobalWwpdb(): void
    {
        if (!$this->wpdbMocked) {
            return;
        }

        if ($this->wpdbExistedBeforeMock) {
            $GLOBALS['wpdb'] = $this->wpdbBeforeMock;
        } else {
            unset($GLOBALS['wpdb']);
        }

        $this->wpdbMocked = false;
    }
}
