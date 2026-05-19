<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use Melograno\UsageTracker\Collectors\BaseCollector;

class AmeliaCollector extends BaseCollector
{
    public function getPluginSlug(): string
    {
        return 'ameliabooking';
    }

    public function getConsentOptionName(): string
    {
        return 'amelia_usage_tracking_consent';
    }

    /**
     * @return array<string, mixed>
     */
    protected function pluginPayload(): array
    {
        $data = [
            'plugin_version' => defined('AMELIA_VERSION') ? AMELIA_VERSION : null,
        ];

        $settings = get_option('amelia_settings');
        if (is_string($settings)) {
            $decoded = json_decode($settings, true);
            if (is_array($decoded) && isset($decoded['activation']['version'])) {
                $data['license'] = $decoded['activation']['version'];
            }
        }

        $data = array_filter($data, static function ($value) {
            return $value !== null;
        });

        return $data;
    }
}
