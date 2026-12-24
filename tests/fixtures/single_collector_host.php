<?php

/**
 * A host that ships one product's collector: loading any other file of src/Collectors/Plugin/
 * fails. Runs the whole life of the tracker. Argument: file name prefix of the product's classes.
 */

declare(strict_types=1);

namespace {
    $product = $argv[1];

    spl_autoload_register(static function (string $class) use ($product): void {
        $prefix = 'Melograno\\UsageTracker\\';
        if (strpos($class, $prefix) !== 0) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        if (strpos($relative, 'Collectors/Plugin/') === 0 && strpos($relative, 'Collectors/Plugin/' . $product) !== 0) {
            throw new \RuntimeException('Class of another product: ' . $class);
        }
        require dirname(__DIR__, 2) . '/src/' . $relative . '.php';
    });

    $options = [];
    $events = [];
    define('ABSPATH', __DIR__ . '/');

    function add_action(string $hook, callable $callback): void {}
    function register_deactivation_hook(string $file, callable $callback): void {}
    function apply_filters(string $hook, $value) { return $value; }
    function __(string $text): string { return $text; }
    function get_plugins(): array { return []; }
    function is_plugin_active(string $plugin): bool { return false; }
    function get_option(string $name, $default = false) { global $options; return $options[$name] ?? $default; }
    function update_option(string $name, $value): bool { global $options; $options[$name] = $value; return true; }
    function delete_option(string $name): bool { global $options; unset($options[$name]); return true; }
    function site_url(): string { return 'https://example.test'; }
    function untrailingslashit(string $value): string { return rtrim($value, '/'); }
    function wp_next_scheduled(string $hook) { global $events; return $events[$hook] ?? false; }
    function wp_schedule_event(int $time, string $recurrence, string $hook): bool { global $events; $events[$hook] = $time; return true; }
    function wp_clear_scheduled_hook(string $hook): int { global $events; unset($events[$hook]); return 1; }

    $class = 'Melograno\\UsageTracker\\Collectors\\Plugin\\' . $product . 'Collector';
    $collector = new $class();
    $tracker = Melograno\UsageTracker\Core\UsageTracker::class;

    $tracker::init($collector, 'host/host.php', '1.0', '1.0');
    $tracker::setConsent(true, $collector);
    $scheduled = count($events);
    $payload = $collector->collect();
    $tracker::setConsent(false, $collector);
    $tracker::deleteStoredOptions($collector);

    if ($scheduled !== 1 || $events !== [] || $options !== [] || !isset($payload['plugin_data'])) {
        fwrite(STDERR, json_encode([$scheduled, $events, $options, $payload]));
        exit(1);
    }

    echo 'ok';
}
