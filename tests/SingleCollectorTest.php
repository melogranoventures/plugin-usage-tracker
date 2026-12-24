<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A host may ship the package with its own collector only, the other files of
 * src/Collectors/Plugin/ left out.
 */
class SingleCollectorTest extends TestCase
{
    /**
     * @dataProvider collectors
     */
    public function testTheTrackerWorksWithOneCollectorShipped(string $collector): void
    {
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg(__DIR__ . '/fixtures/single_collector_host.php') . ' '
                . escapeshellarg($collector) . ' 2>&1',
            $output,
            $exitCode
        );

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame('ok', implode("\n", $output));
    }

    /**
     * The collectors that run without classes of their host plugin.
     *
     * @return array<string, array{string}>
     */
    public function collectors(): array
    {
        return [
            'Amelia Stay' => ['AmeliaStay'],
            'wpDataTables' => ['WpDataTables'],
        ];
    }

    /**
     * Nothing outside src/Collectors/Plugin/ names a product's collector.
     */
    public function testSharedCodeNamesNoProductCollector(): void
    {
        $source = dirname(__DIR__) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;

        foreach ($files as $file) {
            if (strpos($file->getPathname(), $source . '/Collectors/Plugin/') === 0) {
                continue;
            }
            $checked++;
            $this->assertStringNotContainsString(
                'Collectors\\Plugin\\',
                (string) file_get_contents($file->getPathname()),
                $file->getPathname()
            );
        }

        $this->assertGreaterThan(8, $checked);
    }
}
