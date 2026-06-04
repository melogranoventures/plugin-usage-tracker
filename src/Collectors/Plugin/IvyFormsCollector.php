<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use Melograno\UsageTracker\Collectors\BaseCollector;

class IvyFormsCollector extends BaseCollector
{
    /** @var array<string, string> */
    private const LICENSE_TIER_MAP = [
        'lite' => 'lite',
        'essentials' => 'essentials',
        'growth' => 'growth',
        'agency' => 'agency',
    ];

    public function getPluginSlug(): string
    {
        return 'ivyforms';
    }

    public function getConsentOptionName(): string
    {
        return 'ivyforms_usage_tracking_consent';
    }

    /**
     * Maps IvyForms pro.license.plan values to telemetry license slugs.
     */
    public static function normalizeLicenseTier(?string $ivyFormsPlan): ?string
    {
        if ($ivyFormsPlan === null) {
            return null;
        }

        $trimmed = trim($ivyFormsPlan);
        if ($trimmed === '') {
            return 'lite';
        }

        $key = strtolower($trimmed);

        return self::LICENSE_TIER_MAP[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function pluginPayload(): array
    {
        $data = [
            'plugin_version' => defined('IVYFORMS_VERSION') ? IVYFORMS_VERSION : null,
        ];

        $rawPlan = $this->resolveIvyFormsLicence();
        $licenseTier = self::normalizeLicenseTier($rawPlan);
        if ($licenseTier !== null) {
            $data['license'] = $licenseTier;
        }

        $data = array_filter($data, static function ($value) {
            return $value !== null;
        });

        return $data;
    }

    protected function resolveIvyFormsLicence(): ?string
    {
        $raw = get_option('ivyforms_settings');
        if (!is_string($raw) || $raw === '') {
            return 'lite';
        }

        $settings = json_decode($raw, true);
        if (!is_array($settings)) {
            return 'lite';
        }

        $plan = $settings['pro']['license']['plan'] ?? null;

        return is_string($plan) ? $plan : 'lite';
    }
}
