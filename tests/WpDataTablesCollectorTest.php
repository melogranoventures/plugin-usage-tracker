<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\BaseCollector;
use Melograno\UsageTracker\Collectors\Plugin\WpDataTablesCollector;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class WpDataTablesCollectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        if (!defined('WDT_CURRENT_VERSION')) {
            define('WDT_CURRENT_VERSION', '7.4-test');
        }
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testCollectorIdentity(): void
    {
        $collector = new WpDataTablesCollector();

        $this->assertSame('wpdatatables', $collector->getPluginSlug());
        $this->assertSame('wpdatatables_usage_tracking_consent', $collector->getConsentOptionName());
    }

    public function testCronHookName(): void
    {
        $collector = new WpDataTablesCollector();

        $this->assertSame('melograno_usage_tracker_wpdatatables_send', $collector->getCronHookName());
        $this->assertSame(
            $collector->getCronHookName(),
            BaseCollector::cronHookNameForSlug($collector->getPluginSlug())
        );
    }

    /**
     * @dataProvider licenseTierProvider
     */
    public function testNormalizeLicenseTier(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, WpDataTablesCollector::normalizeLicenseTier($input));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public function licenseTierProvider(): array
    {
        return [
            'free' => ['Free', 'free'],
            'starter' => ['Starter', 'starter'],
            'standard' => ['Standard', 'standard'],
            'pro' => ['Pro', 'pro'],
            'developer' => ['Developer', 'developer'],
            'null' => [null, null],
            'unknown' => ['Enterprise', null],
        ];
    }

    public function testPluginPayloadIncludesFreeLicenseWhenNotActivated(): void
    {
        $collector = new class () extends WpDataTablesCollector {
            protected function resolveLicenseTier(): ?string
            {
                return 'free';
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('free', $payload['license'] ?? null);
        $this->assertSame('7.4-test', $payload['plugin_version'] ?? null);
    }

    public function testPluginPayloadIncludesStandardLicenseWhenActivatedWithStandardFiles(): void
    {
        $collector = new class () extends WpDataTablesCollector {
            protected function resolveLicenseTier(): ?string
            {
                return 'standard';
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('standard', $payload['license'] ?? null);
    }

    public function testResolveLicenseTierReturnsNullWhenWdtmcpHelpersUnavailable(): void
    {
        $tier = $this->invokeResolveLicenseTier(new WpDataTablesCollector());

        $this->assertNull($tier);
    }

    public function testResolveLicenseTierUsesWdtmcpFunctions(): void
    {
        $this->registerWdtmcpTierStubs();

        $tier = $this->invokeResolveLicenseTier(new WpDataTablesCollector());

        $this->assertSame('pro', $tier);
    }

    public function testPluginPayloadIncludesContentCounts(): void
    {
        $collector = new class () extends WpDataTablesCollector {
            protected function resolveLicenseTier(): ?string
            {
                return null;
            }

            protected function resolveContentCount(string $contentType): int
            {
                switch ($contentType) {
                    case 'table':
                        return 3;
                    case 'chart':
                        return 1;
                    default:
                        return 0;
                }
            }

            protected function resolveFirstContentCreatedAt(): ?string
            {
                return null;
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(3, $payload['tables_count']);
        $this->assertSame(1, $payload['charts_count']);
        $this->assertArrayNotHasKey('first_content_created_at', $payload);
    }

    public function testPluginPayloadIncludesZeroCounts(): void
    {
        $collector = new class () extends WpDataTablesCollector {
            protected function resolveLicenseTier(): ?string
            {
                return null;
            }

            protected function resolveContentCount(string $contentType): int
            {
                return 0;
            }

            protected function resolveFirstContentCreatedAt(): ?string
            {
                return null;
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(0, $payload['tables_count']);
        $this->assertSame(0, $payload['charts_count']);
    }

    public function testCountPluginRowsRejectsInvalidTableName(): void
    {
        global $wpdb;
        $wpdb = new class () {
            public string $prefix = 'wp_';

            public bool $queried = false;

            public function get_var(string $query): string
            {
                $this->queried = true;

                return '5';
            }
        };

        $result = $this->invokeCountPluginRows(new WpDataTablesCollector(), 'evil; DROP TABLE users--');

        $this->assertSame(0, $result);
        $this->assertFalse($wpdb->queried);
    }

    public function testCountPluginRowsQueriesAllowedTable(): void
    {
        global $wpdb;
        $wpdb = new class () {
            public string $prefix = 'wp_';

            public function get_var(string $query): string
            {
                return '7';
            }
        };

        $result = $this->invokeCountPluginRows(new WpDataTablesCollector(), 'wpdatatables');

        $this->assertSame(7, $result);
    }

    public function testPluginPayloadIncludesFirstContentCreatedAtWhenAvailable(): void
    {
        $collector = new class () extends WpDataTablesCollector {
            protected function resolveLicenseTier(): ?string
            {
                return null;
            }

            protected function resolveContentCount(string $contentType): int
            {
                switch ($contentType) {
                    case 'table':
                        return 5;
                    case 'chart':
                        return 2;
                    default:
                        return 0;
                }
            }

            protected function resolveFirstContentCreatedAt(): ?string
            {
                return '2024-02-10T12:00:00+00:00';
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('2024-02-10T12:00:00+00:00', $payload['first_content_created_at']);
    }

    private function registerWdtmcpTierStubs(): void
    {
        require_once __DIR__ . '/fixtures/wdtmcp_tier_stubs.php';
    }

    private function invokeCountPluginRows(WpDataTablesCollector $collector, string $table): int
    {
        $reflection = new ReflectionClass($collector);
        $method = $reflection->getMethod('countPluginRows');
        $method->setAccessible(true);

        return $method->invoke($collector, $table);
    }

    private function invokeResolveLicenseTier(WpDataTablesCollector $collector): ?string
    {
        $reflection = new ReflectionClass($collector);
        $method = $reflection->getMethod('resolveLicenseTier');
        $method->setAccessible(true);

        return $method->invoke($collector);
    }

    /**
     * @return array<string, mixed>
     */
    private function invokePluginPayload(WpDataTablesCollector $collector): array
    {
        $reflection = new ReflectionClass($collector);
        $method = $reflection->getMethod('pluginPayload');
        $method->setAccessible(true);

        return $method->invoke($collector);
    }
}
