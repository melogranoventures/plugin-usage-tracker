<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Melograno\UsageTracker\Collectors\BaseCollector;
use Melograno\UsageTracker\Collectors\Plugin\AmeliaCollector;
use Melograno\UsageTracker\Collectors\Plugin\AmeliaStayCollector;
use Melograno\UsageTracker\Collectors\Plugin\IvyFormsCollector;
use Melograno\UsageTracker\Collectors\Plugin\WpDataTablesCollector;
use Melograno\UsageTracker\Core\UsageTracker;
use PHPUnit\Framework\TestCase;

class UsageTrackerSchedulingTest extends TestCase
{
    public const OPTION = 'scheduling_test_usage_tracking_consent';

    private const FORMER_HOOK = 'melograno_usage_tracker_scheduling-test_send';

    /** @var int */
    public static $collectCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::$collectCalls = 0;
        $GLOBALS['melograno_usage_tracker_scheduled_events'] = [];
    }

    protected function tearDown(): void
    {
        delete_option(self::OPTION);
        $GLOBALS['melograno_usage_tracker_actions'] = [];
        $GLOBALS['melograno_usage_tracker_scheduled_events'] = [];

        $this->resetTrackers();

        parent::tearDown();
    }

    private function resetTrackers(): void
    {
        $ref = new \ReflectionClass(UsageTracker::class);
        foreach (['bootstrapped', 'instances'] as $property) {
            $prop = $ref->getProperty($property);
            $prop->setAccessible(true);
            $prop->setValue(null, []);
        }
    }

    private function collector(?string $cronHookPrefix = null): BaseCollector
    {
        return new class (null, null, $cronHookPrefix) extends BaseCollector {
            public function getPluginSlug(): string
            {
                return 'scheduling-test';
            }

            public function getConsentOptionName(): string
            {
                return UsageTrackerSchedulingTest::OPTION;
            }

            protected function pluginPayload(): array
            {
                UsageTrackerSchedulingTest::$collectCalls++;

                return [];
            }
        };
    }

    public function testEnablingConsentSchedulesTheFirstSendInsteadOfSendingInline(): void
    {
        $collector = $this->collector();
        UsageTracker::init($collector);

        $before = time();
        UsageTracker::setConsent(true, $collector);

        $this->assertSame(0, self::$collectCalls, 'No payload is collected in the request that enables tracking.');
        $this->assertTrue(has_action($collector->getCronHookName()), 'The scheduled event has a send callback.');
        $this->assertCount(1, $GLOBALS['melograno_usage_tracker_scheduled_events']);

        $event = $GLOBALS['melograno_usage_tracker_scheduled_events'][0];
        $this->assertSame($collector->getCronHookName(), $event['hook']);
        $this->assertSame('weekly', $event['recurrence']);
        $this->assertGreaterThanOrEqual($before, $event['timestamp']);
        $this->assertLessThanOrEqual(time(), $event['timestamp']);
    }

    public function testBootWithConsentOnSchedulesWithoutSending(): void
    {
        update_option(self::OPTION, 1);

        UsageTracker::init($this->collector());

        $this->assertSame(0, self::$collectCalls);
        $this->assertCount(1, $GLOBALS['melograno_usage_tracker_scheduled_events']);
    }

    public function testCronHookKeepsTheLibraryNameUnlessTheHostSuppliesAPrefix(): void
    {
        foreach ([null, '', ' '] as $none) {
            $this->assertSame('melograno_usage_tracker_scheduling-test_send', $this->collector($none)->getCronHookName());
            $this->assertSame([], $this->collector($none)->getReplacedCronHookNames());
        }

        foreach (['hostplugin', 'hostplugin_'] as $prefix) {
            $collector = $this->collector($prefix);
            $this->assertSame('hostplugin_usage_tracker_send', $collector->getCronHookName());
            $this->assertSame(['melograno_usage_tracker_scheduling-test_send'], $collector->getReplacedCronHookNames());
        }
    }

    /**
     * @dataProvider dueTimes
     */
    public function testAPrefixMovesTheScheduledSendAtTheTimeItWasDue(int $offset): void
    {
        update_option(self::OPTION, 1);
        $due = time() + $offset;
        wp_schedule_event($due, 'weekly', self::FORMER_HOOK);

        UsageTracker::init($this->collector('hostplugin'));

        $expected = [['timestamp' => $due, 'recurrence' => 'weekly', 'hook' => 'hostplugin_usage_tracker_send']];
        $this->assertSame($expected, $GLOBALS['melograno_usage_tracker_scheduled_events']);
        $this->assertTrue(has_action('hostplugin_usage_tracker_send'));
        $this->assertFalse(has_action(self::FORMER_HOOK));
        $this->assertSame(0, self::$collectCalls);

        // Later requests leave it as it is.
        $this->resetTrackers();
        UsageTracker::init($this->collector('hostplugin'));
        $this->assertSame($expected, $GLOBALS['melograno_usage_tracker_scheduled_events']);
    }

    /**
     * @return array<string, array{int}>
     */
    public function dueTimes(): array
    {
        return [
            'in three days' => [3 * 86400],
            'overdue' => [-3600],
        ];
    }

    public function testAFormerEventIsOnlyRemovedWhenTheCurrentOneIsScheduled(): void
    {
        update_option(self::OPTION, 1);
        $due = time() + 86400;
        wp_schedule_event($due, 'weekly', 'hostplugin_usage_tracker_send');
        wp_schedule_event(time(), 'weekly', self::FORMER_HOOK);

        UsageTracker::init($this->collector('hostplugin'));

        $this->assertSame(
            [['timestamp' => $due, 'recurrence' => 'weekly', 'hook' => 'hostplugin_usage_tracker_send']],
            $GLOBALS['melograno_usage_tracker_scheduled_events']
        );
    }

    public function testAFormerEventIsOnlyRemovedWhileTrackingIsOff(): void
    {
        update_option(self::OPTION, 0);
        wp_schedule_event(time() + 86400, 'weekly', self::FORMER_HOOK);

        UsageTracker::init($this->collector('hostplugin'));

        $this->assertSame([], $GLOBALS['melograno_usage_tracker_scheduled_events']);
    }

    public function testTurningTrackingOffClearsBothNames(): void
    {
        update_option(self::OPTION, 1);
        $collector = $this->collector('hostplugin');
        UsageTracker::init($collector);
        wp_schedule_event(time(), 'weekly', self::FORMER_HOOK);

        UsageTracker::setConsent(false, $collector);

        $this->assertSame([], $GLOBALS['melograno_usage_tracker_scheduled_events']);
    }

    /**
     * @dataProvider otherProducts
     * @param class-string<BaseCollector> $class
     */
    public function testOtherProductsKeepTheirHook(string $class, string $hook): void
    {
        $collector = new $class();

        $this->assertSame($hook, $collector->getCronHookName());
        $this->assertSame([], $collector->getReplacedCronHookNames());
    }

    /**
     * @return array<string, array{class-string<BaseCollector>, string}>
     */
    public function otherProducts(): array
    {
        return [
            'Amelia' => [AmeliaCollector::class, 'melograno_usage_tracker_ameliabooking_send'],
            'IvyForms' => [IvyFormsCollector::class, 'melograno_usage_tracker_ivyforms_send'],
            'wpDataTables' => [WpDataTablesCollector::class, 'melograno_usage_tracker_wpdatatables_send'],
            'Amelia Stay without a prefix' => [AmeliaStayCollector::class, 'melograno_usage_tracker_ameliastay_send'],
        ];
    }

    public function testAmeliaStayTakesThePrefixOfItsHost(): void
    {
        $collector = new AmeliaStayCollector(null, null, 'ameliastay');

        $this->assertSame('ameliastay_usage_tracker_send', $collector->getCronHookName());
        $this->assertSame(['melograno_usage_tracker_ameliastay_send'], $collector->getReplacedCronHookNames());
    }
}
