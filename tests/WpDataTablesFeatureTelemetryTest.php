<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\Plugin\WpDataTablesFeatureTelemetry;
use PHPUnit\Framework\TestCase;

class WpDataTablesFeatureTelemetryTest extends TestCase
{
    private bool $wpdbMocked = false;

    private bool $wpdbExistedBeforeMock = false;

    /** @var mixed */
    private $wpdbBeforeMock;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        $this->restoreGlobalWwpdb();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testCollectAggregatesSkinsAndFeatures(): void
    {
        $this->mockGlobalWwpdb(new class () {
            public string $prefix = 'wp_';

            public function get_results(string $query, $output = OBJECT)
            {
                return [
                    [
                        'sorting' => '1',
                        'filtering' => '1',
                        'advanced_settings' => json_encode([
                            'tableSkin' => 'material',
                            'fixed_header' => 0,
                            'fixed_columns' => 1,
                        ]),
                    ],
                    [
                        'sorting' => '1',
                        'filtering' => '0',
                        'advanced_settings' => json_encode([
                            'tableSkin' => 'light',
                            'fixed_header' => 1,
                            'fixed_columns' => 0,
                        ]),
                    ],
                    [
                        'sorting' => '0',
                        'filtering' => '1',
                        'advanced_settings' => json_encode([
                            'tableSkin' => 'material',
                            'fixed_header' => false,
                            'fixed_columns' => true,
                        ]),
                    ],
                ];
            }
        });

        $result = WpDataTablesFeatureTelemetry::collect();

        $this->assertSame(['material' => 2, 'light' => 1], $result['skins']);
        $this->assertSame(
            [
                'sorting' => true,
                'filtering' => true,
                'fixedHeader' => true,
                'fixedColumns' => true,
            ],
            $result['features']
        );
        $this->assertSame(
            [
                'sorting' => ['usage_count' => 2],
                'filtering' => ['usage_count' => 2],
                'fixedHeader' => ['usage_count' => 1],
                'fixedColumns' => ['usage_count' => 2],
            ],
            $result['feature_metrics']
        );
    }

    public function testCollectOmitsFeaturesWithZeroUsage(): void
    {
        $this->mockGlobalWwpdb(new class () {
            public string $prefix = 'wp_';

            public function get_results(string $query, $output = OBJECT)
            {
                return [
                    [
                        'sorting' => '1',
                        'filtering' => '0',
                        'advanced_settings' => json_encode([
                            'tableSkin' => 'aqua',
                            'fixed_header' => 0,
                            'fixed_columns' => 0,
                        ]),
                    ],
                ];
            }
        });

        $result = WpDataTablesFeatureTelemetry::collect();

        $this->assertSame(['sorting' => true], $result['features']);
        $this->assertSame(0, $result['feature_metrics']['filtering']['usage_count']);
        $this->assertSame(0, $result['feature_metrics']['fixedHeader']['usage_count']);
        $this->assertSame(0, $result['feature_metrics']['fixedColumns']['usage_count']);
        $this->assertArrayNotHasKey('filtering', $result['features']);
        $this->assertArrayNotHasKey('fixedHeader', $result['features']);
        $this->assertArrayNotHasKey('fixedColumns', $result['features']);
    }

    public function testCollectFallsBackToBaseSkinWhenMissingOrInvalid(): void
    {
        update_option('wdtBaseSkin', 'graphite');

        $this->mockGlobalWwpdb(new class () {
            public string $prefix = 'wp_';

            public function get_results(string $query, $output = OBJECT)
            {
                return [
                    [
                        'sorting' => '0',
                        'filtering' => '0',
                        'advanced_settings' => json_encode(['tableSkin' => 'not-a-skin']),
                    ],
                    [
                        'sorting' => '0',
                        'filtering' => '0',
                        'advanced_settings' => '{}',
                    ],
                    [
                        'sorting' => '0',
                        'filtering' => '0',
                        'advanced_settings' => 'not-json',
                    ],
                ];
            }
        });

        $result = WpDataTablesFeatureTelemetry::collect();

        $this->assertSame(['graphite' => 3], $result['skins']);
        $this->assertSame([], $result['features']);

        delete_option('wdtBaseSkin');
    }

    public function testCollectReturnsEmptyWhenNoTables(): void
    {
        $this->mockGlobalWwpdb(new class () {
            public string $prefix = 'wp_';

            public function get_results(string $query, $output = OBJECT)
            {
                return [];
            }
        });

        $result = WpDataTablesFeatureTelemetry::collect();

        $this->assertSame([], $result['skins']);
        $this->assertSame([], $result['features']);
        $this->assertSame(
            [
                'sorting' => ['usage_count' => 0],
                'filtering' => ['usage_count' => 0],
                'fixedHeader' => ['usage_count' => 0],
                'fixedColumns' => ['usage_count' => 0],
            ],
            $result['feature_metrics']
        );
    }

    public function testCollectReturnsEmptyWhenQueryFails(): void
    {
        $this->mockGlobalWwpdb(new class () {
            public string $prefix = 'wp_';

            public string $last_error = 'Table does not exist';

            public function get_results(string $query, $output = OBJECT)
            {
                return null;
            }
        });

        $result = WpDataTablesFeatureTelemetry::collect();

        $this->assertSame([], $result['skins']);
        $this->assertSame([], $result['features']);
        $this->assertSame(0, $result['feature_metrics']['sorting']['usage_count']);
    }

    /**
     * @param object $wpdb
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
