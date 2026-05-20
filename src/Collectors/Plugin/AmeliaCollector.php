<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors\Plugin;

use Melograno\UsageTracker\Collectors\BaseCollector;

class AmeliaCollector extends BaseCollector
{
    /** @var array<string, string> */
    private const LICENSE_TIER_MAP = [
        'lite' => 'lite',
        'starter' => 'starter',
        'basic' => 'standard',
        'pro' => 'pro',
        'developer' => 'elite',
    ];

    public function getPluginSlug(): string
    {
        return 'ameliabooking';
    }

    public function getConsentOptionName(): string
    {
        return 'amelia_usage_tracking_consent';
    }

    /**
     * Maps Amelia activation.licence values to telemetry license slugs.
     */
    public static function normalizeLicenseTier(?string $ameliaLicence): ?string
    {
        if ($ameliaLicence === null) {
            return null;
        }

        $trimmed = trim($ameliaLicence);
        if ($trimmed === '') {
            return 'elite';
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
            'plugin_version' => defined('AMELIA_VERSION') ? AMELIA_VERSION : null,
        ];

        $rawLicence = $this->resolveAmeliaLicence();
        $licenseTier = self::normalizeLicenseTier($rawLicence);
        if ($licenseTier !== null) {
            $data['license'] = $licenseTier;
        }

        $firstBooking = $this->resolveFirstBookingCreatedAt();
        if ($firstBooking !== null) {
            $data['first_booking_created_at'] = $firstBooking;
        }

        $data = array_filter($data, static function ($value) {
            return $value !== null;
        });

        return $data;
    }

    protected function resolveAmeliaLicence(): ?string
    {
        if (!class_exists('AmeliaBooking\Infrastructure\Licence\Licence')) {
            return null;
        }

        $licence = \AmeliaBooking\Infrastructure\Licence\Licence::getLicence();

        return is_string($licence) ? $licence : null;
    }

    private function resolveFirstBookingCreatedAt(): ?string
    {
        $repository = $this->getCustomerBookingRepository();
        if ($repository === null) {
            return null;
        }

        try {
            $minCreated = $repository->getEarliestCreatedAt();
        } catch (\Throwable $e) {
            return null;
        }

        if ($minCreated === null || $minCreated === '') {
            return null;
        }

        $timestamp = strtotime($minCreated);
        if ($timestamp === false) {
            return null;
        }

        return gmdate('c', $timestamp);
    }

    /**
     * @return \AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository|null
     */
    protected function getCustomerBookingRepository()
    {
        if (!defined('AMELIA_PATH')) {
            return null;
        }

        $containerPath = AMELIA_PATH . '/src/Infrastructure/ContainerConfig/container.php';
        if (!is_readable($containerPath)) {
            return null;
        }

        try {
            /** @var \AmeliaBooking\Infrastructure\Common\Container $container */
            $container = require $containerPath;

            return $container->get('domain.booking.customerBooking.repository');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
