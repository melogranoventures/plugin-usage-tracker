<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use Melograno\UsageTracker\Collectors\BaseCollector;
use Melograno\UsageTracker\Core\UsageTracker;
use PHPUnit\Framework\TestCase;

class UsageTrackerSchedulingTest extends TestCase
{
    public const OPTION = 'scheduling_test_usage_tracking_consent';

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

        $ref = new \ReflectionClass(UsageTracker::class);
        foreach (['bootstrapped', 'instances'] as $property) {
            $prop = $ref->getProperty($property);
            $prop->setAccessible(true);
            $prop->setValue(null, []);
        }

        parent::tearDown();
    }

    private function collector(): BaseCollector
    {
        return new class () extends BaseCollector {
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
}
