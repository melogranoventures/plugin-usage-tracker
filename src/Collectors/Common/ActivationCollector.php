<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Common;

class ActivationCollector
{
    /**
     * @return array<string, mixed>
     */
    public function collect(?string $activationTableName = null): array
    {
        $data = [
            'active_plugin_count' => null,
            'theme' => null,
        ];

        if (function_exists('get_plugins') && function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $plugins = get_plugins();
            $active = 0;

            foreach (array_keys($plugins) as $plugin) {
                if (is_plugin_active($plugin)) {
                    $active++;
                }
            }

            $data['active_plugin_count'] = $active;
        }

        if (function_exists('wp_get_theme')) {
            $theme = wp_get_theme();
            $data['theme'] = $theme->get('Name');
        }

        if ($activationTableName !== null) {
            try {
                global $wpdb;
                $tableName = $wpdb->prefix . $activationTableName;
                $createTime = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT CREATE_TIME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
                        $tableName
                    )
                );
                if ($createTime !== null && $createTime !== '') {
                    $activatedTimestamp = strtotime($createTime);
                    if ($activatedTimestamp !== false) {
                        $data['first_activated_at'] = gmdate('c', $activatedTimestamp);
                    }
                }
            } catch (\Throwable $e) {
                // Silently skip — never break the payload for a metadata query
            }
        }

        return array_filter($data, static function ($value) {
            return $value !== null;
        });
    }
}
