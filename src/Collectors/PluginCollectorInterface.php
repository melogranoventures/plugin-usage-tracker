<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors;

interface PluginCollectorInterface
{
    public function getPluginSlug(): string;

    public function getConsentOptionName(): string;

    public function getCronHookName(): string;

    public function getCronSchedule(): string;

    public function getActivationTableName(): ?string;

    /**
     * @return array<string, mixed>
     */
    public function collect(): array;
}
