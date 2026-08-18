<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Melograno\UsageTracker\Collectors\Plugin\IvyFormsFeatureTelemetry;
use PHPUnit\Framework\TestCase;

class IvyFormsFeatureTelemetryTest extends TestCase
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

    public function testCollectReturnsEmptyWhenNoSettingsOrDb(): void
    {
        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertSame([], $result['features']);
        $this->assertSame([], $result['templates']);
    }

    public function testCollectReportsEnabledIntegrationNotInUseAsFalse(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'integrations' => [
                'mailchimp' => ['enabled' => true],
            ],
        ]);
        $this->mockWpdb([]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertSame(['mailchimp' => false], $result['features']);
    }

    public function testCollectReportsIntegrationInUseFromFormSettings(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'integrations' => [
                'wpdatatables' => ['enabled' => true],
            ],
        ]);
        $this->mockWpdb([
            'get_col' => [
                [json_encode(['wpdatatables' => ['enabled' => true]])], // integrationSettings
                [], // settings (multipage)
                [], // field types
            ],
            'get_var' => [0, 0, 0, 0, 0, 0],
            'get_results' => [[]],
        ]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertTrue($result['features']['wpdatatables']);
    }

    public function testCollectReportsSecurityAndMcpFeatures(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'security' => [
                'recaptcha' => ['siteKey' => 'site', 'secretKey' => 'secret'],
                'turnstile' => ['siteKey' => '', 'secretKey' => ''],
            ],
            'general' => [
                'mcp_enabled' => true,
            ],
        ]);
        $this->mockWpdb([]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertTrue($result['features']['recaptcha']);
        $this->assertTrue($result['features']['mcp']);
        $this->assertArrayNotHasKey('turnstile', $result['features']);
    }

    public function testCollectReportsConversationalAndFieldTypes(): void
    {
        $this->mockWpdb([
            'get_col' => [
                [], // integrationSettings
                [], // settings multipage
                ['signature', 'likert', 'text'], // field types
            ],
            'get_var' => [
                0, // google sheets
                0, // webhooks
                0, // zapier
                2, // conversational
                0, // smart logic notifications
                0, // smart logic confirmations
                0, // multiple confirmations
            ],
            'get_results' => [[]],
        ]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertTrue($result['features']['conversational']);
        $this->assertTrue($result['features']['signature']);
        $this->assertTrue($result['features']['likert']);
        $this->assertArrayNotHasKey('text', $result['features']);
    }

    public function testCollectReportsTemplates(): void
    {
        $this->mockWpdb([
            'get_col' => [[], [], []],
            'get_var' => [0, 0, 0, 0, 0, 0, 0],
            'get_results' => [[
                ['templateId' => 'contact_form', 'cnt' => '2'],
                ['templateId' => 'blank_form', 'cnt' => '4'],
            ]],
        ]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertSame([
            'contact_form' => 2,
            'blank_form' => 4,
        ], $result['templates']);
    }

    public function testCollectLetsCollectionExceptionsPropagate(): void
    {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            public function get_col($query = null)
            {
                throw new \RuntimeException('db unavailable');
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('db unavailable');

        IvyFormsFeatureTelemetry::collect();
    }

    public function testCollectNormalizesPublicApiKey(): void
    {
        $GLOBALS['melograno_usage_tracker_options']['ivyforms_settings'] = json_encode([
            'integrations' => [
                'public-api' => ['enabled' => true],
            ],
        ]);
        $this->mockWpdb([
            'get_col' => [[], [], []],
            'get_var' => [0, 0, 0, 0, 0, 0, 0],
            'get_results' => [[]],
        ]);

        $result = IvyFormsFeatureTelemetry::collect();

        $this->assertArrayHasKey('public_api', $result['features']);
        $this->assertArrayNotHasKey('public-api', $result['features']);
    }

    /**
     * @param array{
     *     get_col?: list<mixed>,
     *     get_var?: list<mixed>,
     *     get_results?: list<mixed>
     * } $queues
     */
    private function mockWpdb(array $queues): void
    {
        $colQueue = $queues['get_col'] ?? [];
        $varQueue = $queues['get_var'] ?? [];
        $resultsQueue = $queues['get_results'] ?? [];

        $GLOBALS['wpdb'] = new class ($colQueue, $varQueue, $resultsQueue) {
            public string $prefix = 'wp_';

            /** @var list<mixed> */
            private array $colQueue;

            /** @var list<mixed> */
            private array $varQueue;

            /** @var list<mixed> */
            private array $resultsQueue;

            /**
             * @param list<mixed> $colQueue
             * @param list<mixed> $varQueue
             * @param list<mixed> $resultsQueue
             */
            public function __construct(array $colQueue, array $varQueue, array $resultsQueue)
            {
                $this->colQueue = $colQueue;
                $this->varQueue = $varQueue;
                $this->resultsQueue = $resultsQueue;
            }

            public function get_col($query = null)
            {
                if ($this->colQueue === []) {
                    return [];
                }

                return array_shift($this->colQueue);
            }

            public function get_var($query = null, $x = 0, $y = 0)
            {
                if ($this->varQueue === []) {
                    return 0;
                }

                return array_shift($this->varQueue);
            }

            public function get_results($query = null, $output = OBJECT)
            {
                if ($this->resultsQueue === []) {
                    return [];
                }

                return array_shift($this->resultsQueue);
            }
        };
    }
}
