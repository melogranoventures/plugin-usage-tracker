<?php

declare(strict_types=1);

namespace Melograno\UsageTracker\Collectors;

use Melograno\UsageTracker\Collectors\Common\ActivationCollector;
use Melograno\UsageTracker\Collectors\Common\WpEnvironmentCollector;

abstract class BaseCollector implements PluginCollectorInterface, ReplacesCronHooksInterface
{
    /** @var WpEnvironmentCollector */
    private $environmentCollector;

    /** @var ActivationCollector */
    private $activationCollector;

    /** @var string */
    private $cronHookPrefix = '';

    /**
     * @param string|null $cronHookPrefix The host plugin's own hook prefix without a trailing
     *                                    underscore, e.g. `ameliastay`. The cron hook is then
     *                                    `<prefix>_usage_tracker_send`. Without it the hook keeps
     *                                    the library's name (cronHookNameForSlug()).
     */
    public function __construct(
        ?WpEnvironmentCollector $environmentCollector = null,
        ?ActivationCollector $activationCollector = null,
        ?string $cronHookPrefix = null
    ) {
        $this->environmentCollector = $environmentCollector ?? new WpEnvironmentCollector();
        $this->activationCollector = $activationCollector ?? new ActivationCollector();
        $this->cronHookPrefix = rtrim(trim((string) $cronHookPrefix), '_');
    }

    public function getCronHookName(): string
    {
        return $this->cronHookPrefix === ''
            ? self::cronHookNameForSlug($this->getPluginSlug())
            : self::cronHookNameForPrefix($this->cronHookPrefix);
    }

    /**
     * @return list<string> The library's name of the hook, once the host supplies a prefix.
     */
    public function getReplacedCronHookNames(): array
    {
        return $this->cronHookPrefix === ''
            ? []
            : [self::cronHookNameForSlug($this->getPluginSlug())];
    }

    public function getCronSchedule(): string
    {
        return 'weekly';
    }

    public static function cronHookNameForSlug(string $pluginSlug): string
    {
        return 'melograno_usage_tracker_' . $pluginSlug . '_send';
    }

    public static function cronHookNameForPrefix(string $prefix): string
    {
        return $prefix . '_usage_tracker_send';
    }

    public function collect(): array
    {
        return [
            'schema_version' => 1,
            'sent_at' => gmdate('c'),
            'plugin' => $this->getPluginSlug(),
            'common' => $this->commonPayload(),
            'plugin_data' => $this->pluginPayload(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function commonPayload(): array
    {
        return [
            'environment' => $this->environmentCollector->collect(),
            'activation' => $this->activationCollector->collect(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function pluginPayload(): array;
}
