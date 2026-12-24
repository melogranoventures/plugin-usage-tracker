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

    public function testEnabledAndConnectedGatewayReportsTrueWithTransactionCount(): void
    {
        $result = AmeliaStayFeatureTelemetry::collect(
            $this->createWpdbMock([self::property(1, true, true)], [['cnt' => '7']])
        );

        $this->assertSame(['square' => true], $result['features']);
        $this->assertSame(['square' => ['usage_count' => 7]], $result['feature_metrics']);
    }

    public function testEnabledGatewayWithoutConnectionReportsFalse(): void
    {
        $result = AmeliaStayFeatureTelemetry::collect(
            $this->createWpdbMock([self::property(1, true, false)], [['cnt' => '0']])
        );

        $this->assertSame(['square' => false], $result['features']);
        $this->assertSame(['square' => ['usage_count' => 0]], $result['feature_metrics']);
    }

    public function testDisabledWithZeroUsageIsOmittedAndDisabledWithHistoryEmitsMetricsOnly(): void
    {
        $properties = [self::property(1, false, true)];

        $this->assertSame(
            ['features' => [], 'feature_metrics' => []],
            AmeliaStayFeatureTelemetry::collect($this->createWpdbMock($properties, [['cnt' => '0']]))
        );
        $this->assertSame(
            ['features' => [], 'feature_metrics' => ['square' => ['usage_count' => 5]]],
            AmeliaStayFeatureTelemetry::collect($this->createWpdbMock($properties, [['cnt' => '5']]))
        );
    }

    public function testMultiPropertyAggregationMarksGatewayConfiguredIfAnyActivePropertyIsConnected(): void
    {
        $result = AmeliaStayFeatureTelemetry::collect($this->createWpdbMock(
            [self::property(1, true, false), self::property(2, true, true), self::property(3, false, false)],
            [['cnt' => '2']]
        ));

        $this->assertSame(['square' => true], $result['features']);
        $this->assertSame(['square' => ['usage_count' => 2]], $result['feature_metrics']);
    }

    /**
     * What the free plugin does not store or use itself is the add-on's to report.
     */
    public function testReadsNoCredentialAndNothingOfAnAddOnFeature(): void
    {
        $wpdb = $this->createWpdbMock([self::property(1, true, true)], [['cnt' => '1']]);

        AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertCount(7, $wpdb->queries);
        $sql = strtolower(implode("\n", $wpdb->queries));
        foreach (
            [
                'token', 'secret', 'publishable_key', 'stripe', 'paypal', 'woocommerce',
                'ical', 'coupon', 'extra', 'invoice', 'licen',
            ] as $excluded
        ) {
            $this->assertStringNotContainsString($excluded, $sql);
        }
        $this->assertStringNotContainsString('*', str_replace('count(*)', '', $sql));
        $this->assertStringContainsString('r.cta = 1 or r.ctd = 1 or r.stop_sell = 1', $sql);
    }

    public function testExcludesDemoPropertyFromAllPropertyQueriesAndSkipsGlobalTablesWhenOnlyDemoExists(): void
    {
        update_option('ameliastay_demo', ['property_id' => 99]);

        $wpdb = $this->createWpdbMock(
            [self::property(99, true, true)],
            [['cnt' => '10', 'property_id' => 99]],
            null,
            null,
            [
                ['kind' => 'tax', 'is_inclusive' => 1, 'is_compound' => 1, 'property_id' => 99],
                ['kind' => 'fee', 'is_inclusive' => 0, 'is_compound' => 0, 'property_id' => 99],
            ],
            null,
            [
                'amenities' => [['present' => 1]],
                'rate_plans' => [['present' => 1, 'property_id' => 99]],
                'restrictions' => [['present' => 1, 'property_id' => 99]],
                'cancellation_policies' => [['present' => 1, 'property_id' => 99]],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['features' => [], 'feature_metrics' => []], $result);
        $this->assertCount(6, $wpdb->queries);
        foreach ($wpdb->queries as $query) {
            $this->assertStringContainsString('!= 99', $query);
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
                self::property(1, true, true),
            ],
            [],
            null,
            'Table wp_amst_payments does not exist'
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['square' => true], $result['features']);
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
                ['cnt' => '5'],
            ],
            'Table wp_amst_properties does not exist',
            null
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame([], $result['features']);
        $this->assertSame(['square' => ['usage_count' => 5]], $result['feature_metrics']);
    }

    public function testCollectsActiveTaxesFeesInclusiveExclusiveAndCompoundFlags(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                self::property(1, true, true),
            ],
            [
                ['cnt' => '4'],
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
                'square' => true,
                'taxes' => true,
                'taxInclusive' => true,
                'taxExclusive' => true,
                'taxCompound' => true,
                'fees' => true,
            ],
            $result['features']
        );
        $this->assertSame(['square' => ['usage_count' => 4]], $result['feature_metrics']);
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
                self::property(1, true, true),
            ],
            [
                ['cnt' => '2'],
            ],
            null,
            null,
            [],
            'Table wp_amst_charge_rules does not exist'
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['square' => true], $result['features']);
        $this->assertSame(['square' => ['usage_count' => 2]], $result['feature_metrics']);
    }

    public function testCollectsPricingAndStayRuleFeatures(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                self::property(1, false, false),
            ],
            [],
            null,
            null,
            [],
            null,
            [
                'amenities' => [['present' => 1]],
                'rate_plans' => [['present' => 1]],
                'restrictions' => [['present' => 1]],
                'cancellation_policies' => [['present' => 1]],
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(
            [
                'customAmenities' => true,
                'derivedRatePlans' => true,
                'restrictions' => true,
                'cancellationPolicies' => true,
            ],
            $result['features']
        );
        $this->assertSame([], $result['feature_metrics']);
    }

    public function testExtraTableErrorsDoNotBreakOtherFeatures(): void
    {
        $wpdb = $this->createWpdbMock(
            [
                self::property(1, false, false),
            ],
            [],
            null,
            null,
            [],
            null,
            [
                'amenities' => [['present' => 1]],
                'rate_plans' => [['present' => 1]],
                'restrictions' => [['present' => 1]],
            ],
            [
                'rate_plans' => 'Table wp_amst_rate_plans missing',
                'restrictions' => 'Table wp_amst_restrictions missing',
            ]
        );

        $result = AmeliaStayFeatureTelemetry::collect($wpdb);

        $this->assertSame(['customAmenities' => true], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
    }

    /**
     * @return array<string, int>
     */
    private static function property(int $id, bool $enabled, bool $connected): array
    {
        return ['id' => $id, 'square_enabled' => (int) $enabled, 'square_connected' => (int) $connected];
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
                        'amenities' => 'amst_amenities',
                        'rate_plans' => 'amst_rate_plans',
                        'restrictions' => 'amst_restrictions',
                        'cancellation_policies' => 'amst_cancellation_policies',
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
