<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\BaseCollector;
use Melograno\UsageTracker\Collectors\Plugin\IvyFormsCollector;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class IvyFormsCollectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        if (!defined('IVYFORMS_VERSION')) {
            define('IVYFORMS_VERSION', '1.0.0-test');
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['melograno_usage_tracker_options']['ivyforms_settings']);
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testCollectorIdentity(): void
    {
        $collector = new IvyFormsCollector();

        $this->assertSame('ivyforms', $collector->getPluginSlug());
        $this->assertSame('ivyforms_usage_tracking_consent', $collector->getConsentOptionName());
    }

    public function testCronHookName(): void
    {
        $collector = new IvyFormsCollector();

        $this->assertSame('melograno_usage_tracker_ivyforms_send', $collector->getCronHookName());
        $this->assertSame(
            $collector->getCronHookName(),
            BaseCollector::cronHookNameForSlug($collector->getPluginSlug())
        );
    }

    public function testCronSchedule(): void
    {
        $this->assertSame('weekly', (new IvyFormsCollector())->getCronSchedule());
    }

    /**
     * @dataProvider licenseTierProvider
     */
    public function testNormalizeLicenseTier(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, IvyFormsCollector::normalizeLicenseTier($input));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public function licenseTierProvider(): array
    {
        return [
            'lite' => ['Lite', 'lite'],
            'essentials' => ['Essentials', 'essentials'],
            'growth' => ['Growth', 'growth'],
            'agency' => ['Agency', 'agency'],
            'empty string' => ['', null],
            'whitespace' => ['  ', null],
            'null' => [null, null],
            'unknown' => ['Enterprise', null],
        ];
    }

    public function testPluginPayloadIncludesLicenseFromSettings(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveLicence(): ?string
            {
                return 'Growth';
            }

            protected function resolveRecordCounts(): array
            {
                return [];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('growth', $payload['license'] ?? null);
    }

    public function testPluginPayloadOmitsLicenseWhenLicenceUnavailable(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveLicence(): ?string
            {
                return null;
            }

            protected function resolveRecordCounts(): array
            {
                return [];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('license', $payload);
    }

    public function testResolveLicenceReturnsLiteWhenProIsNotInstalled(): void
    {
        unset($GLOBALS['melograno_usage_tracker_options']['ivyforms_settings']);

        $collector = new IvyFormsCollector();
        $plan = $this->invokeResolveLicence($collector);

        $this->assertSame('lite', $plan);
    }

    public function testResolveLicenceReturnsLiteWhenProInstalledWithoutPlan(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'general' => ['wcagBackend' => false],
        ]);

        $collector = new class () extends IvyFormsCollector {
            protected function isProPluginActive(): bool
            {
                return true;
            }
        };

        $plan = $this->invokeResolveLicence($collector);

        $this->assertSame('lite', $plan);
    }

    public function testResolveLicenceReturnsPaidPlanFromProSettings(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'pro' => [
                'license' => [
                    'status' => 'valid',
                    'plan' => 'growth',
                ],
            ],
        ]);

        $collector = new class () extends IvyFormsCollector {
            protected function isProPluginActive(): bool
            {
                return true;
            }
        };

        $plan = $this->invokeResolveLicence($collector);

        $this->assertSame('growth', $plan);
    }

    public function testPluginPayloadIncludesLiteForFreeInstall(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveLicence(): ?string
            {
                return 'lite';
            }

            protected function resolveRecordCounts(): array
            {
                return [];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('lite', $payload['license'] ?? null);
    }

    public function testPluginPayloadIncludesRecordCounts(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveLicence(): ?string
            {
                return 'lite';
            }

            protected function resolveRecordCounts(): array
            {
                return [
                    'forms_count' => 5,
                    'active_forms_count' => 3,
                    'inactive_forms_count' => 2,
                    'submissions_count' => 42,
                    'first_form_created_at' => '2024-03-15T10:00:00+00:00',
                ];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(5, $payload['forms_count'] ?? null);
        $this->assertSame(3, $payload['active_forms_count'] ?? null);
        $this->assertSame(2, $payload['inactive_forms_count'] ?? null);
        $this->assertSame(42, $payload['submissions_count'] ?? null);
        $this->assertSame('2024-03-15T10:00:00+00:00', $payload['first_form_created_at'] ?? null);
    }

    public function testPluginPayloadOmitsFirstFormCreatedAtWhenUnavailable(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveRecordCounts(): array
            {
                return [
                    'active_forms_count' => 1,
                    'inactive_forms_count' => 0,
                    'submissions_count' => 0,
                ];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('first_form_created_at', $payload);
    }

    public function testPluginPayloadOmitsRecordCountsWhenTablesUnavailable(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveRecordCounts(): array
            {
                return [];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('forms_count', $payload);
        $this->assertArrayNotHasKey('active_forms_count', $payload);
        $this->assertArrayNotHasKey('inactive_forms_count', $payload);
        $this->assertArrayNotHasKey('submissions_count', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function invokePluginPayload(IvyFormsCollector $collector): array
    {
        $reflection = new ReflectionClass($collector);
        $method = $reflection->getMethod('pluginPayload');
        $method->setAccessible(true);

        return $method->invoke($collector);
    }

    private function invokeResolveLicence(IvyFormsCollector $collector): ?string
    {
        $reflection = new ReflectionClass($collector);
        $method = $reflection->getMethod('resolveLicence');
        $method->setAccessible(true);

        return $method->invoke($collector);
    }
}
