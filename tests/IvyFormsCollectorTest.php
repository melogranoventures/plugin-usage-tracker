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
            'empty string' => ['', 'lite'],
            'whitespace' => ['  ', 'lite'],
            'null' => [null, null],
            'unknown' => ['Enterprise', null],
        ];
    }

    public function testPluginPayloadIncludesLicenseFromSettings(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveIvyFormsLicence(): ?string
            {
                return 'Growth';
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('growth', $payload['license'] ?? null);
    }

    public function testPluginPayloadOmitsLicenseWhenLicenceUnavailable(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveIvyFormsLicence(): ?string
            {
                return null;
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('license', $payload);
    }

    public function testPluginPayloadIncludesLiteForFreeInstall(): void
    {
        $collector = new class () extends IvyFormsCollector {
            protected function resolveIvyFormsLicence(): ?string
            {
                return 'lite';
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame('lite', $payload['license'] ?? null);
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
}
