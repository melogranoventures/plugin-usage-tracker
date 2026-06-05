<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use IvyForms\Common\Exceptions\QueryExecutionException;
use IvyForms\Repository\Entry\EntryRepository;
use IvyForms\Repository\Form\FormRepository;
use IvyForms\Services\InstallActions\DB\Entry\EntriesTable;
use IvyForms\Services\InstallActions\DB\Form\FormsTable;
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

        $key = strtolower(trim($ivyFormsPlan));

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

        $rawPlan = $this->resolveLicence();
        $licenseTier = self::normalizeLicenseTier($rawPlan);
        if ($licenseTier !== null) {
            $data['license'] = $licenseTier;
        }

        $data = array_merge($data, $this->resolveRecordCounts());

        $data = array_filter($data, static function ($value) {
            return $value !== null;
        });

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveRecordCounts(): array
    {
        try {
            $formRepository = new FormRepository(FormsTable::getTableName());
            $formCounts = $formRepository->getFilterCount();

            $activeCount = (int) ($formCounts['publishedTrueCount'] ?? 0);
            $inactiveCount = (int) ($formCounts['publishedFalseCount'] ?? 0);

            $data = [
                'active_forms_count' => $activeCount,
                'forms_count' => $inactiveCount + $activeCount,
            ];

            $minCreated = $formRepository->getEarliestCreatedAt();
            if (!empty($minCreated)) {
                $data['first_form_created_at'] = gmdate('c', strtotime($minCreated));
            }

            $entryRepository = new EntryRepository(EntriesTable::getTableName());
            $entryCounts = $entryRepository->getFilterCount();
            $data['submissions_count'] = (int) ($entryCounts['readTrueCount'] ?? 0)
                + (int) ($entryCounts['readFalseCount'] ?? 0);

            return $data;
        } catch (QueryExecutionException $exception) {
            return [];
        }
    }

    protected function resolveLicence(): ?string
    {
        if (!$this->isProPluginActive()) {
            return 'lite';
        }

        $raw = get_option('ivyforms_settings');
        if (empty($raw)) {
            return 'lite';
        }

        $settings = json_decode($raw, true);
        if (!is_array($settings)) {
            return null;
        }

        $plan = $settings['pro']['license']['plan'] ?? null;

        if (!is_string($plan) || trim($plan) === '') {
            return 'lite';
        }

        return $plan;
    }

    protected function isProPluginActive(): bool
    {
        if (defined('IVYFORMS_PRO_VERSION')) {
            return true;
        }

        return class_exists('IvyFormsPro\\Plugin\\Plugin', false);
    }
}
