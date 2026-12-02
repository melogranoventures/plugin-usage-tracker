<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\Plugin\IvyFormsPaymentTelemetry;
use PHPUnit\Framework\TestCase;

class IvyFormsPaymentTelemetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        unset($GLOBALS['melograno_usage_tracker_options']['ivyforms_settings']);
        unset($GLOBALS['wpdb']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['melograno_usage_tracker_options']['ivyforms_settings']);
        unset($GLOBALS['wpdb']);
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testCollectReturnsEmptyWithoutSettingsOrDb(): void
    {
        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame([], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
        $this->assertSame([], $result['profile']);
    }

    public function testCollectReportsConnectedGatewaysWhenPaymentsTableIsMissing(): void
    {
        $this->setPaymentSettings([
            'stripe' => ['enabled' => true, 'connected' => true, 'livemode' => true],
        ]);
        $wpdb = $this->mockWpdb([], false);

        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame(['stripe' => false], $result['features']);
        $this->assertSame([], $result['feature_metrics']);
        $this->assertSame(['payment_gateway_modes' => ['stripe' => 'live']], $result['profile']);
        $this->assertCount(1, $wpdb->queries, 'Only the table-existence probe may run');
    }

    public function testCollectReportsCountsGatewaysAndModes(): void
    {
        $this->setPaymentSettings([
            'stripe' => ['enabled' => true, 'connected' => true, 'livemode' => true],
            'paypal' => ['enabled' => true, 'connected' => true, 'environment' => 'sandbox'],
            'square' => ['connected' => true, 'currency' => 'USD'],
        ]);
        $month = gmdate('Y-m');
        $this->mockWpdb([
            'LOWER(status)' => [
                ['k' => 'succeeded', 'n' => '20'],
                ['k' => 'failed', 'n' => '2'],
                ['k' => 'refunded', 'n' => '1'],
                ['k' => 'requires_review', 'n' => '3'],
            ],
            'LOWER(paymentMethod)' => [
                ['k' => 'paypal', 'n' => '13'],
                ['k' => 'stripe', 'n' => '7'],
                ['k' => 'cash', 'n' => '4'],
            ],
            'UPPER(currency)' => [
                ['k' => 'USD', 'n' => '16'],
                ['k' => 'EUR', 'n' => '4'],
                ['k' => 'XX', 'n' => '1'],
            ],
            'DATE_FORMAT' => [
                ['k' => $month, 'n' => '5'],
                ['k' => '2026-09', 'n' => '15'],
                ['k' => 'garbage', 'n' => '1'],
            ],
            'COUNT(DISTINCT formId)' => '3',
        ]);

        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame(['stripe' => true, 'paypal' => true, 'square' => false], $result['features']);
        $this->assertSame(
            ['stripe' => ['usage_count' => 7], 'paypal' => ['usage_count' => 13]],
            $result['feature_metrics']
        );
        $this->assertSame([
            'payments_count' => 26,
            'payment_forms_count' => 3,
            'payment_statuses' => ['succeeded' => 20, 'failed' => 2, 'refunded' => 1],
            'payment_methods' => ['paypal' => 13, 'stripe' => 7],
            'payment_currencies' => ['USD' => 16, 'EUR' => 4],
            'payments_by_month' => [$month => 5, '2026-09' => 15],
            'payment_gateway_modes' => ['stripe' => 'live', 'paypal' => 'test'],
        ], $result['profile']);
    }

    public function testCollectKeepsVolumeOfDisconnectedGateway(): void
    {
        $this->setPaymentSettings([
            'paypal' => ['enabled' => true, 'connected' => false, 'environment' => 'sandbox'],
        ]);
        $this->mockWpdb([
            'LOWER(status)' => [['k' => 'succeeded', 'n' => '2']],
            'LOWER(paymentMethod)' => [['k' => 'paypal', 'n' => '2']],
            'UPPER(currency)' => [['k' => 'USD', 'n' => '2']],
            'DATE_FORMAT' => [],
            'COUNT(DISTINCT formId)' => '1',
        ]);

        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame([], $result['features']);
        $this->assertSame(['paypal' => ['usage_count' => 2]], $result['feature_metrics']);
        $this->assertArrayNotHasKey('payment_gateway_modes', $result['profile']);
        $this->assertArrayNotHasKey('payments_by_month', $result['profile'], 'Empty maps must not be sent');
    }

    public function testCollectReportsZeroCountsWithoutEmptyMaps(): void
    {
        $this->mockWpdb([
            'LOWER(status)' => [],
            'LOWER(paymentMethod)' => [],
            'UPPER(currency)' => [],
            'DATE_FORMAT' => [],
            'COUNT(DISTINCT formId)' => '0',
        ]);

        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame(['payments_count' => 0, 'payment_forms_count' => 0], $result['profile']);
    }

    public function testCollectReturnsNullWhenAQueryFails(): void
    {
        $this->setPaymentSettings([
            'stripe' => ['enabled' => true, 'connected' => true, 'livemode' => false],
        ]);
        $this->mockWpdb([
            'LOWER(status)' => [['k' => 'succeeded', 'n' => '1']],
            'LOWER(paymentMethod)' => [['k' => 'stripe', 'n' => '1']],
            'UPPER(currency)' => null,
            'DATE_FORMAT' => [],
            'COUNT(DISTINCT formId)' => '1',
        ]);

        $this->assertNull(IvyFormsPaymentTelemetry::collect());
    }

    public function testCollectReturnsNullWhenTheTableProbeFails(): void
    {
        $this->setPaymentSettings([
            'stripe' => ['enabled' => true, 'connected' => true, 'livemode' => true],
        ]);
        $wpdb = $this->mockWpdb([], null);

        $this->assertNull(IvyFormsPaymentTelemetry::collect());
        $this->assertCount(1, $wpdb->queries, 'No payments query may run after a failed probe');
    }

    public function testCollectClampsCountsToBiLimit(): void
    {
        $this->mockWpdb([
            'LOWER(status)' => [['k' => 'succeeded', 'n' => '1000001'], ['k' => 'failed', 'n' => '5']],
            'LOWER(paymentMethod)' => [['k' => 'stripe', 'n' => '1000001']],
            'UPPER(currency)' => [],
            'DATE_FORMAT' => [],
            'COUNT(DISTINCT formId)' => '2',
        ]);

        $result = IvyFormsPaymentTelemetry::collect();

        $this->assertSame(1000000, $result['profile']['payments_count']);
        $this->assertSame(1000000, $result['profile']['payment_statuses']['succeeded']);
        $this->assertSame(['usage_count' => 1000000], $result['feature_metrics']['stripe']);
    }

    public function testMonthlyHistoryStartsElevenMonthsBeforeCurrentMonth(): void
    {
        $wpdb = $this->mockWpdb([
            'LOWER(status)' => [],
            'LOWER(paymentMethod)' => [],
            'UPPER(currency)' => [],
            'DATE_FORMAT' => [],
            'COUNT(DISTINCT formId)' => '0',
        ]);

        IvyFormsPaymentTelemetry::collect();

        $expectedStart = gmdate('Y-m-01 00:00:00', (int) gmmktime(0, 0, 0, (int) gmdate('n') - 11, 1, (int) gmdate('Y')));
        $monthly = array_values(array_filter($wpdb->queries, static function (string $sql): bool {
            return strpos($sql, 'DATE_FORMAT') !== false;
        }));
        $this->assertCount(1, $monthly);
        $this->assertStringContainsString("dateCreated >= '{$expectedStart}'", $monthly[0]);
        $this->assertStringContainsString("status = 'succeeded'", $monthly[0]);
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function setPaymentSettings(array $payment): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'payment' => $payment,
        ]);
    }

    /**
     * Answers each query by the first fragment it contains; a null answer fails the query.
     *
     * @param array<string, mixed> $answers query fragment => rows (get_results) or scalar (get_var)
     * @param bool|null $tableExists null makes the SHOW TABLES probe itself fail
     */
    private function mockWpdb(array $answers, ?bool $tableExists = true): object
    {
        $GLOBALS['wpdb'] = new class ($answers, $tableExists) {
            public string $prefix = 'wp_';

            public string $last_error = '';

            /** @var list<string> */
            public array $queries = [];

            /** @var array<string, mixed> */
            private array $answers;

            private ?bool $tableExists;

            /**
             * @param array<string, mixed> $answers
             */
            public function __construct(array $answers, ?bool $tableExists)
            {
                $this->answers = $answers;
                $this->tableExists = $tableExists;
            }

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, ...$args): string
            {
                return str_replace('%s', "'" . $args[0] . "'", $query);
            }

            public function get_var($query = null)
            {
                $query = (string) $query;
                $this->queries[] = $query;
                $this->last_error = '';

                if (strpos($query, 'SHOW TABLES LIKE') === 0) {
                    if ($this->tableExists === null) {
                        $this->last_error = 'MySQL server has gone away';
                    }

                    return $this->tableExists ? 'wp_ivyforms_payments' : null;
                }

                return $this->answer($query);
            }

            public function get_results($query = null, $output = OBJECT)
            {
                $query = (string) $query;
                $this->queries[] = $query;
                $this->last_error = '';

                return $this->answer($query);
            }

            /**
             * @return mixed
             */
            private function answer(string $query)
            {
                foreach ($this->answers as $fragment => $answer) {
                    if (strpos($query, $fragment) === false) {
                        continue;
                    }
                    if ($answer === null) {
                        $this->last_error = "Unknown column in '{$fragment}'";
                    }

                    return $answer;
                }

                $this->last_error = 'Unexpected query';

                return null;
            }
        };

        return $GLOBALS['wpdb'];
    }
}
