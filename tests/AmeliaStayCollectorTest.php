<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Melograno\UsageTracker\Collectors\BaseCollector;
use Melograno\UsageTracker\Collectors\ConsentNoticeCollectorInterface;
use Melograno\UsageTracker\Collectors\Plugin\AmeliaStayCollector;
use Melograno\UsageTracker\Core\UsageTracker;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class AmeliaStayCollectorTest extends TestCase
{
    private const CONSENT_OPTION = 'ameliastay_usage_tracking_consent';

    private const NOTICE_OPTION = 'ameliastay_show_usage_tracking_notice';

    private bool $wpdbMocked = false;

    private bool $wpdbExistedBeforeMock = false;

    /** @var mixed */
    private $wpdbBeforeMock;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        if (!defined('AMELIA_STAY_VERSION')) {
            define('AMELIA_STAY_VERSION', '0.1.0-test');
        }

        if (!defined('AMELIA_STAY_URL')) {
            define('AMELIA_STAY_URL', 'https://example.com/wp-content/plugins/amelia-stay/');
        }

        delete_option(self::CONSENT_OPTION);
        delete_option(self::NOTICE_OPTION);
        delete_option(self::CONSENT_OPTION . '_declined');
        delete_option('ameliastay_demo');
        delete_option('ameliastay_ai');
    }

    protected function tearDown(): void
    {
        $this->restoreGlobalWwpdb();
        delete_option(self::CONSENT_OPTION);
        delete_option(self::NOTICE_OPTION);
        delete_option(self::CONSENT_OPTION . '_declined');
        delete_option('ameliastay_demo');
        delete_option('ameliastay_ai');
        $this->resetUsageTrackerStaticState();
        Monkey\tearDown();
        parent::tearDown();
    }

    private function resetUsageTrackerStaticState(): void
    {
        $ref = new ReflectionClass(UsageTracker::class);

        foreach (['bootstrapped', 'instances'] as $property) {
            $prop = $ref->getProperty($property);
            $prop->setAccessible(true);
            $prop->setValue([]);
        }
    }

    public function testCollectorIdentity(): void
    {
        $collector = new AmeliaStayCollector();

        $this->assertInstanceOf(ConsentNoticeCollectorInterface::class, $collector);
        $this->assertSame('ameliastay', $collector->getPluginSlug());
        $this->assertSame(self::CONSENT_OPTION, $collector->getConsentOptionName());
        $this->assertSame(self::NOTICE_OPTION, $collector->getNoticeOptionName());
        $this->assertSame('ameliastay', $collector->getConsentNoticeAjaxPrefix());
        $this->assertNull($collector->getOptInMigrationVersion());
        $this->assertFalse($collector->shouldMigrateConsentOnUpgrade());
        $this->assertSame('weekly', $collector->getCronSchedule());
        $this->assertSame('melograno_usage_tracker_ameliastay_send', $collector->getCronHookName());
        $this->assertSame(
            $collector->getCronHookName(),
            BaseCollector::cronHookNameForSlug($collector->getPluginSlug())
        );
    }

    public function testGetConsentNoticePresentation(): void
    {
        $presentation = (new AmeliaStayCollector())->getConsentNoticePresentation();

        $this->assertSame('#4a3bd6', $presentation['accentColor']);
        $this->assertSame(
            'https://example.com/wp-content/plugins/amelia-stay/public/img/amelia-logo-admin-icon.svg',
            $presentation['iconUrl']
        );
        $this->assertSame('Amelia Stay', $presentation['iconAlt']);
        $this->assertSame('Improve Amelia Stay', $presentation['title']);
        $this->assertStringContainsString('anonymous data', $presentation['description']);
        $this->assertSame('Improve plugin', $presentation['enableLabel']);
        $this->assertSame('Learn more', $presentation['learnMoreLabel']);
        $this->assertSame('https://wpamelia.com/usage-data-privacy/', $presentation['learnMoreUrl']);
        $this->assertSame('Dismiss this notice.', $presentation['dismissLabel']);
        $this->assertSame('ameliastay-admin', $presentation['spaPageId']);
        $this->assertSame('#ameliastay-admin', $presentation['spaAppRootSelector']);
    }

    public function testInitArmsNoticeForFreeInstall(): void
    {
        $collector = new class () extends AmeliaStayCollector {
            protected function isProPluginActive(): bool
            {
                return false;
            }
        };

        $this->assertFalse($collector->shouldEnableConsentByDefault());
        $this->assertTrue($collector->shouldShowAdminNotice());

        UsageTracker::init($collector, 'amelia-stay/amelia-stay.php');

        $this->assertSame('yes', get_option(self::NOTICE_OPTION));
        $this->assertSame(0, (int) get_option(self::CONSENT_OPTION));
    }

    public function testInitEnablesConsentWithoutNoticeForProInstall(): void
    {
        $collector = new class () extends AmeliaStayCollector {
            protected function isProPluginActive(): bool
            {
                return true;
            }

            public function collect(): array
            {
                return [
                    'schema_version' => 1,
                    'sent_at' => gmdate('c'),
                    'plugin' => $this->getPluginSlug(),
                    'common' => [],
                    'plugin_data' => $this->pluginPayload(),
                ];
            }

            protected function pluginPayload(): array
            {
                return [
                    'plugin_version' => AMELIA_STAY_VERSION,
                    'license' => 'starter',
                    'license_activated' => true,
                ];
            }
        };

        $this->assertTrue($collector->shouldEnableConsentByDefault());

        UsageTracker::init($collector, 'amelia-stay/amelia-stay.php');

        $this->assertFalse(metadata_exists('option', self::NOTICE_OPTION));
        $this->assertSame(1, (int) get_option(self::CONSENT_OPTION));
    }

    public function testProActivatedAfterFreeInstallTurnsConsentOnAndDismissesNotice(): void
    {
        UsageTracker::init($this->stayCollector(false), 'amelia-stay/amelia-stay.php');

        $this->assertSame(0, (int) get_option(self::CONSENT_OPTION));
        $this->assertSame('yes', get_option(self::NOTICE_OPTION));

        $this->resetUsageTrackerStaticState();
        UsageTracker::init($this->stayCollector(true), 'amelia-stay/amelia-stay.php');

        $this->assertSame(1, (int) get_option(self::CONSENT_OPTION));
        $this->assertSame('no', get_option(self::NOTICE_OPTION));
    }

    public function testProActivatedAfterDismissedNoticeKeepsConsentOff(): void
    {
        UsageTracker::init($this->stayCollector(false), 'amelia-stay/amelia-stay.php');
        update_option(self::NOTICE_OPTION, 'no');

        $this->resetUsageTrackerStaticState();
        UsageTracker::init($this->stayCollector(true), 'amelia-stay/amelia-stay.php');

        $this->assertSame(0, (int) get_option(self::CONSENT_OPTION));
        $this->assertSame('no', get_option(self::NOTICE_OPTION));
    }

    public function testProActivatedAfterOptOutFromSettingsKeepsConsentOff(): void
    {
        $free = $this->stayCollector(false);
        UsageTracker::init($free, 'amelia-stay/amelia-stay.php');
        UsageTracker::setConsent(true, $free);
        UsageTracker::setConsent(false, $free);

        $this->resetUsageTrackerStaticState();
        UsageTracker::init($this->stayCollector(true), 'amelia-stay/amelia-stay.php');

        $this->assertSame(0, (int) get_option(self::CONSENT_OPTION));
        $this->assertSame('no', get_option(self::NOTICE_OPTION));
    }

    public function testFreeInstallKeepsConsentOffOnLaterBoots(): void
    {
        UsageTracker::init($this->stayCollector(false), 'amelia-stay/amelia-stay.php');

        $this->resetUsageTrackerStaticState();
        UsageTracker::init($this->stayCollector(false), 'amelia-stay/amelia-stay.php');

        $this->assertSame(0, (int) get_option(self::CONSENT_OPTION));
        $this->assertSame('yes', get_option(self::NOTICE_OPTION));
    }

    private function stayCollector(bool $proActive): AmeliaStayCollector
    {
        return new class ($proActive) extends AmeliaStayCollector {
            private bool $proActive;

            public function __construct(bool $proActive)
            {
                parent::__construct();
                $this->proActive = $proActive;
            }

            protected function isProPluginActive(): bool
            {
                return $this->proActive;
            }
        };
    }

    public function testRenderConsentAdminNoticeSkipsUnrelatedAndWelcomePagesAndRendersOnStayAdmin(): void
    {
        Functions\when('wp_unslash')->returnArg();
        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('get_current_screen')->justReturn(null);
        Functions\when('wp_create_nonce')->justReturn('test-nonce');
        Functions\when('esc_attr')->returnArg();
        Functions\when('esc_attr_e')->alias(static function (string $text): void {
            echo $text;
        });
        Functions\when('esc_url')->returnArg();
        Functions\when('esc_html')->returnArg();
        Functions\when('esc_js')->returnArg();
        Functions\when('wp_json_encode')->alias(static function ($value): string {
            return (string) json_encode($value);
        });

        $enqueued = [];
        Functions\when('wp_enqueue_style')->alias(static function (string $handle, string $src) use (&$enqueued): void {
            $enqueued[] = [$handle, $src];
        });

        $previousPage = $_GET['page'] ?? null;

        try {
            $collector = new AmeliaStayCollector();

            $_GET['page'] = 'plugins';
            ob_start();
            $collector->renderConsentAdminNotice();
            $this->assertSame('', ob_get_clean());
            $this->assertSame([], $enqueued);

            $_GET['page'] = 'ameliastay-welcome';
            ob_start();
            $collector->renderConsentAdminNotice();
            $this->assertSame('', ob_get_clean());
            $this->assertSame([], $enqueued);

            $_GET['page'] = 'ameliastay-settings';
            ob_start();
            $collector->renderConsentAdminNotice();
            $html = (string) ob_get_clean();

            $this->assertStringContainsString('melograno-usage-tracking-notice-ameliastay', $html);
            $this->assertStringContainsString('#ameliastay-admin', $html);
            $this->assertSame([
                [
                    'ameliastay-usage-tracking-notice-css',
                    'https://example.com/wp-content/plugins/amelia-stay/vendor/melograno/usage-tracker/resources/usage-tracking-notice.css',
                ],
            ], $enqueued);
        } finally {
            if ($previousPage === null) {
                unset($_GET['page']);
            } else {
                $_GET['page'] = $previousPage;
            }
        }
    }

    /**
     * @dataProvider licenseTierProvider
     */
    public function testNormalizeLicenseTier(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, AmeliaStayCollector::normalizeLicenseTier($input));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public function licenseTierProvider(): array
    {
        return [
            'free' => ['free', 'free'],
            'starter' => ['Starter', 'starter'],
            'basic' => ['BASIC', 'basic'],
            'professional' => ['professional', 'professional'],
            'developer' => ['Developer', 'developer'],
            'empty string' => ['', null],
            'whitespace' => ['   ', null],
            'null' => [null, null],
            'unknown' => ['enterprise', null],
        ];
    }

    public function testPluginPayloadIncludesCountsAndFeatures(): void
    {
        $wpdb = $this->createStayProfileWpdbMock(
            4,
            18,
            [
                ['type' => 'hotel', 'cnt' => '1'],
                ['type' => 'vacation_rental', 'cnt' => '2'],
            ]
        );
        $this->mockGlobalWwpdb($wpdb);

        $this->answerAddOnData([
            'license' => 'Basic',
            'license_activated' => true,
            'features' => ['stripe' => true, 'payPal' => false, 'square' => false],
            'feature_metrics' => [
                'stripe' => ['usage_count' => 11],
                'payPal' => ['usage_count' => 0],
            ],
        ]);

        $collector = new class () extends AmeliaStayCollector {
            protected function resolveFeatures(): ?array
            {
                return [
                    'features' => ['square' => true, 'taxes' => true],
                    'feature_metrics' => ['square' => ['usage_count' => 3]],
                ];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(AMELIA_STAY_VERSION, $payload['plugin_version']);
        $this->assertSame('basic', $payload['license']);
        $this->assertTrue($payload['license_activated']);
        $this->assertSame(3, $payload['properties_count']);
        $this->assertSame(['hotel' => 1, 'vacation_rental' => 2], $payload['property_types']);
        $this->assertSame(4, $payload['accommodation_types_count']);
        $this->assertSame(18, $payload['accommodations_count']);
        $this->assertSame(
            ['square' => true, 'taxes' => true, 'stripe' => true, 'payPal' => false],
            $payload['features'],
            'The free plugin keeps its own value under a key the add-on answers too.'
        );
        $this->assertSame(
            [
                'square' => ['usage_count' => 3],
                'stripe' => ['usage_count' => 11],
                'payPal' => ['usage_count' => 0],
            ],
            $payload['feature_metrics']
        );
    }

    public function testPluginPayloadSerializesEmptyFeaturesAsObjectAndExcludesDemoProperty(): void
    {
        update_option('ameliastay_demo', ['property_id' => 77]);
        $wpdb = $this->createStayProfileWpdbMock(2, 0, []);
        $this->mockGlobalWwpdb($wpdb);

        $collector = new class () extends AmeliaStayCollector {
            protected function resolveFeatures(): ?array
            {
                return [
                    'features' => [],
                    'feature_metrics' => [],
                ];
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(0, $payload['properties_count']);
        $this->assertArrayNotHasKey('property_types', $payload);
        $this->assertSame(2, $payload['accommodation_types_count']);
        $this->assertSame(0, $payload['accommodations_count']);
        $this->assertInstanceOf(\stdClass::class, $payload['features']);
        $this->assertSame('{}', json_encode($payload['features']));
        $this->assertArrayNotHasKey('feature_metrics', $payload);
        $this->assertCount(3, $wpdb->queries);
        $this->assertStringContainsString('id != 77', $wpdb->queries[0]);
        $this->assertStringContainsString('p.id != 77', $wpdb->queries[1]);
        $this->assertStringContainsString('p.id != 77', $wpdb->queries[2]);
    }

    public function testPluginPayloadOmitsAccommodationTypesCountWhenDatabaseUnavailable(): void
    {
        $this->mockGlobalWwpdb(null);

        $collector = new AmeliaStayCollector();

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('accommodation_types_count', $payload);
        $this->assertInstanceOf(\stdClass::class, $payload['features']);
    }

    public function testPluginPayloadOmitsAccommodationTypesCountWhenQueryThrows(): void
    {
        $wpdb = new class () {
            public string $prefix = 'wp_';

            public function get_var(string $query): ?string
            {
                throw new \RuntimeException('DB error');
            }
        };
        $this->mockGlobalWwpdb($wpdb);

        $collector = new AmeliaStayCollector();

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('accommodation_types_count', $payload);
    }

    public function testPluginPayloadOmitsAccommodationTypesCountOnDatabaseLastError(): void
    {
        $wpdb = new class () {
            public string $prefix = 'wp_';

            public string $last_error = '';

            public function get_var(string $query): string
            {
                $this->last_error = 'Table missing';

                return '0';
            }
        };
        $this->mockGlobalWwpdb($wpdb);

        $collector = new AmeliaStayCollector();

        $payload = $this->invokePluginPayload($collector);

        $this->assertArrayNotHasKey('properties_count', $payload);
        $this->assertArrayNotHasKey('property_types', $payload);
        $this->assertArrayNotHasKey('accommodation_types_count', $payload);
        $this->assertArrayNotHasKey('accommodations_count', $payload);
    }

    /**
     * @dataProvider setupMethodProvider
     * @param mixed $state
     */
    public function testPluginPayloadReportsSetupMethod($state, ?string $expected): void
    {
        if ($state !== null) {
            update_option('ameliastay_ai', $state);
        }

        $payload = $this->invokePluginPayload(new AmeliaStayCollector());

        if ($expected === null) {
            $this->assertArrayNotHasKey('setup_method', $payload);

            return;
        }

        $this->assertSame($expected, $payload['setup_method']);
    }

    /**
     * @return array<string, array{mixed, string|null}>
     */
    public function setupMethodProvider(): array
    {
        return [
            'no state' => [null, null],
            'consent only, nothing applied' => [['consent' => ['terms_version' => '1']], null],
            'manual form' => [['applied_plan_id' => 'manual', 'applied_at' => '2026-11-27T10:00:00Z'], 'manual'],
            'ai plan' => [['applied_plan_id' => 'plan_01HXYZ', 'applied_at' => '2026-11-27T10:00:00Z'], 'ai'],
            'empty plan id' => [['applied_plan_id' => ''], null],
            'malformed state' => ['not-an-array', null],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPayloadWithoutAnAddOnAnswerIsTheFreePayloadAndReadsNoAddOnOption(): void
    {
        define('AMELIA_STAY_PRO_VERSION', '0.1.0');
        define('AMELIA_STAY_PRO_LICENSE_TIER', 'professional');
        $GLOBALS['melograno_usage_tracker_options_read'] = [];
        $this->mockGlobalWwpdb(null);

        $payload = $this->invokePluginPayload(new AmeliaStayCollector());

        $this->assertSame('free', $payload['license']);
        $this->assertFalse($payload['license_activated']);
        $this->assertSame('{}', json_encode($payload['features']));
        $this->assertArrayNotHasKey('feature_metrics', $payload);
        $read = array_values(array_unique($GLOBALS['melograno_usage_tracker_options_read']));
        sort($read);
        $this->assertSame(['ameliastay_ai', 'ameliastay_demo'], $read);
    }

    public function testAddOnFilterGetsTheFreeDefaultsAndTheDemoProperty(): void
    {
        update_option('ameliastay_demo', ['property_id' => 77]);
        $calls = [];
        Functions\when('apply_filters')->alias(static function (...$args) use (&$calls) {
            $calls[] = $args;

            return $args[1];
        });

        $this->invokePluginPayload(new AmeliaStayCollector());

        $this->assertSame([[
            'ameliastay_usage_add_on_data',
            ['license' => 'free', 'license_activated' => false, 'features' => [], 'feature_metrics' => []],
            77,
        ]], $calls);
    }

    public function testAddOnFeaturesAreSentWhenTheFreeOnesCannotBeRead(): void
    {
        $this->answerAddOnData(['features' => ['coupons' => true]]);
        $collector = new class () extends AmeliaStayCollector {
            protected function resolveFeatures(): ?array
            {
                return null;
            }
        };

        $payload = $this->invokePluginPayload($collector);

        $this->assertSame(['coupons' => true], $payload['features']);
        $this->assertSame('free', $payload['license']);
    }

    /**
     * @dataProvider unusableAddOnAnswers
     * @param mixed $answer
     */
    public function testUnusableAddOnValuesAreLeftOut($answer): void
    {
        $this->mockGlobalWwpdb(null);
        $this->answerAddOnData($answer);

        $payload = $this->invokePluginPayload(new AmeliaStayCollector());

        $this->assertSame('free', $payload['license']);
        $this->assertFalse($payload['license_activated']);
        $this->assertSame('{}', json_encode($payload['features']));
        $this->assertArrayNotHasKey('feature_metrics', $payload);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function unusableAddOnAnswers(): array
    {
        return [
            'null' => [null],
            'text' => ['yes'],
            'empty' => [[]],
            'wrong types' => [[
                'license' => ['starter'],
                'license_activated' => '1',
                'features' => ['coupons' => 1, 0 => true],
                'feature_metrics' => [
                    'stripe' => 4,
                    'payPal' => ['usage_count' => '4'],
                    3 => ['usage_count' => 4],
                ],
            ]],
            'lists missing' => [['features' => 'coupons', 'feature_metrics' => null]],
        ];
    }

    public function testUnknownAddOnLicenseTierIsLeftOutOfThePayload(): void
    {
        $this->answerAddOnData(['license' => 'enterprise', 'license_activated' => true]);

        $payload = $this->invokePluginPayload(new AmeliaStayCollector());

        $this->assertArrayNotHasKey('license', $payload);
        $this->assertTrue($payload['license_activated']);
    }

    public function testThrowingAddOnLeavesTheFreePayload(): void
    {
        Functions\when('apply_filters')->alias(static function (): void {
            throw new \RuntimeException('add-on failure');
        });

        $payload = $this->invokePluginPayload(new AmeliaStayCollector());

        $this->assertSame('free', $payload['license']);
        $this->assertFalse($payload['license_activated']);
    }

    /**
     * @param mixed $answer
     */
    private function answerAddOnData($answer): void
    {
        Functions\when('apply_filters')->alias(static function (string $hook, $value) use ($answer) {
            return $hook === AmeliaStayCollector::ADD_ON_DATA_FILTER ? $answer : $value;
        });
    }

    /**
     * @param list<array<string, mixed>> $propertyTypeRows
     */
    private function createStayProfileWpdbMock(
        ?int $typesCount,
        ?int $accommodationsCount,
        array $propertyTypeRows = []
    ): object {
        return new class ($typesCount, $accommodationsCount, $propertyTypeRows) {
            public string $prefix = 'wp_';

            public string $lastQuery = '';

            /** @var list<string> */
            public array $queries = [];

            private ?int $typesCount;

            private ?int $accommodationsCount;

            /** @var list<array<string, mixed>> */
            private array $propertyTypeRows;

            /**
             * @param list<array<string, mixed>> $propertyTypeRows
             */
            public function __construct(?int $typesCount, ?int $accommodationsCount, array $propertyTypeRows)
            {
                $this->typesCount = $typesCount;
                $this->accommodationsCount = $accommodationsCount;
                $this->propertyTypeRows = $propertyTypeRows;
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
                $this->lastQuery = $query;
                $this->queries[] = $query;

                if (strpos($query, 'amst_properties') !== false) {
                    return $this->propertyTypeRows;
                }

                return [];
            }

            public function get_var(string $query): ?string
            {
                $this->lastQuery = $query;
                $this->queries[] = $query;

                if (strpos($query, 'amst_accommodations ') !== false) {
                    return $this->accommodationsCount === null ? null : (string) $this->accommodationsCount;
                }

                return $this->typesCount === null ? null : (string) $this->typesCount;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function invokePluginPayload(AmeliaStayCollector $collector): array
    {
        $ref = new ReflectionClass($collector);
        $method = $ref->getMethod('pluginPayload');
        $method->setAccessible(true);

        return $method->invoke($collector);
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
