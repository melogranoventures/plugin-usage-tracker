# melograno/usage-tracker

Shared WordPress library for anonymous plugin usage telemetry across Melograno products (Amelia, Amelia Stay, wpDataTables, IvyForms).

## Plugin integration

After Composer autoload is loaded:

**Amelia** (includes upgrade migration when crossing the opt-in release version):

```php
$savedVersion = /* host plugin version stored before upgrade */;
$collector = new \Melograno\UsageTracker\Collectors\Plugin\AmeliaCollector();

\Melograno\UsageTracker\Core\UsageTracker::init($collector, __FILE__, $savedVersion, '1.2.3');
```

**IvyForms** (no upgrade migration — notice state is stored in `ivyforms_show_usage_tracking_notice`):

```php
$collector = new \Melograno\UsageTracker\Collectors\Plugin\IvyFormsCollector();

\Melograno\UsageTracker\Core\UsageTracker::init($collector, __FILE__);
```

**Amelia Stay** (cron hook under the plugin's own prefix):

```php
$collector = new \Melograno\UsageTracker\Collectors\Plugin\AmeliaStayCollector(null, null, 'ameliastay');

\Melograno\UsageTracker\Core\UsageTracker::init($collector, __FILE__);
```

When the collector implements `ConsentNoticeCollectorInterface`, `init()` registers a deferred admin notice in `admin_footer`, enable/dismiss AJAX handlers, and calls `renderConsentAdminNotice()` on the collector when the notice should be shown. The notice is injected after the host admin UI has loaded (for SPA pages such as Amelia, it waits until the app root has mounted).

Each product collector defines `getPluginSlug()`, `getConsentOptionName()`, and (for opt-in flows) notice/migration settings via `ConsentNoticeCollectorInterface`. Product-specific banner branding (accent color, icon, labels) is returned from `getConsentNoticePresentation()` and rendered via the shared `resources/usage-tracking-notice.php` template.

Host plugin settings UI should read/write consent via `UsageTracker::getSettings()` / `UsageTracker::updateSettings()`. Enabling consent automatically dismisses the admin notice. When disabling consent from general settings, pass `armNoticeOnDisable` as `false` (default) so the notice is dismissed as a definitive opt-out. Pass `true` only for non-definitive flows such as the welcome wizard.

Pass `$savedVersion` and the current plugin version to `init()` when the collector uses upgrade migration (Amelia). IvyForms does not require version arguments.

Call `init()` on every request, including WP-Cron requests (for example on `plugins_loaded`), not only in the admin. `init()` registers the cron callback that sends the report, so a WP-Cron request without it runs the due event with nothing to call. Sending needs a working WP-Cron: with `DISABLE_WP_CRON` and no system cron, no report is sent.

New-install consent defaults are applied automatically on boot when the consent option has never been stored (`ConsentNoticeCollectorInterface` collectors only). A collector that implements `ReappliesDefaultConsentInterface` (Amelia Stay, IvyForms) has the default applied again on later boots while consent is off and the notice is still armed, so a site that activates the Pro plugin after the base plugin starts sending without anyone opting in again. Turning tracking off through `updateSettings()` / `setConsent()` (settings or welcome wizard) is recorded in `<consent option>_declined`, and dismissing the notice disarms it, so both opt-outs are kept. Once the notice is dismissed or tracking is enabled, the notice option stays `'no'` across later plugin updates; a host call that turns tracking off with `armNoticeOnDisable` set to `true` arms it again.

On Amelia admin pages that strip third-party notices, the usage notice still renders via `admin_footer` and does not need to be re-registered on `admin_notices`. For manual rendering (e.g. tests), use:

```php
\Melograno\UsageTracker\Core\UsageTracker::renderConsentAdminNotice();
```

### Cron hook name

The send runs on `melograno_usage_tracker_<slug>_send`. A host that wants the hook under its own prefix passes it as the third argument of the collector (`BaseCollector::__construct()`); the hook is then `<prefix>_usage_tracker_send`. At the next boot an event still scheduled under the library's name is moved to the new one at the time it was due, so no send is skipped or repeated, and the old event is unscheduled. Without a prefix nothing changes. A host that lists its cron hooks for uninstall should list both names: `BaseCollector::cronHookNameForPrefix($prefix)` and `BaseCollector::cronHookNameForSlug($slug)`.

### Shipping one collector only

Nothing outside `src/Collectors/Plugin/` refers to a product's collector, so a host may leave the other products' files in that folder out of its package (keep every file that starts with the product's name, e.g. `AmeliaStayCollector.php` and `AmeliaStayFeatureTelemetry.php`). A collector with options of its own to delete at uninstall implements `StoresUsageDataInterface`.

### Build-time setup (once per plugin)

1. Add the dependency:

```json
"require": {
  "melograno/usage-tracker": "^1.0"
}
```

2. Optionally include in [Strauss](https://github.com/BrianHenryIE/strauss) `packages` if you need a prefixed copy (`AmeliaVendor\Melograno\UsageTracker\...`). Amelia loads the package **without** Strauss prefixing so `Melograno\UsageTracker` resolves via Composer autoload.

3. Run `composer install` (and Strauss if used) before packaging the plugin.

### Local path repository (development)

```json
"repositories": [
  {
    "type": "path",
    "url": "../plugin-usage-tracker"
  }
]
```

## What the library provides

- Weekly WP Cron send to `https://bi.melograno.io/v1/usage` (override with `MELOGRANO_BI_GATE_URL`); the first run is due as soon as consent is on and normally goes out in a separate WP-Cron request, not in the request that turned it on (with `ALTERNATE_WP_CRON`, WordPress runs due events at the end of the current request)
- Per-plugin consent `wp_option` (name from collector; host UI writes it; library reads it for cron/send)
- `NoticeManager` for admin notice option state; auto-dismiss when consent is enabled
- `ConsentNoticeService` for upgrade migration and new-install consent defaults
- `ConsentNoticeCollectorInterface::getConsentNoticePresentation()` for per-product banner branding
- `ConsentNoticeCollectorInterface::renderConsentAdminNotice()` for host-branded admin notice UI
- Common collectors (WP environment, activation stats)
- Product collectors: `AmeliaCollector`, `AmeliaStayCollector`, `WpDataTablesCollector`, `IvyFormsCollector` (with `IvyFormsFeatureTelemetry` and `IvyFormsPaymentTelemetry`)
- `sha256` site identifier (no raw site URL in payload)
- Deactivation (when `__FILE__` passed to `init`): clears scheduled cron only; consent option is kept
- Uninstall: `UsageTracker::deleteStoredOptions()` removes consent and notice options

## Development

```bash
composer install
composer test
```

## Payload schema

```json
{
  "schema_version": 1,
  "sent_at": "2026-05-19T12:00:00Z",
  "plugin": "ameliabooking",
  "site_id": "<sha256 of site_url>",
  "common": { "environment": {}, "activation": {} },
  "plugin_data": {}
}
```

For `wpdatatables`, `plugin_data` may include:

- `tables_count` / `charts_count` — total content counts
- `table_types` — map of `table_type` → count (e.g. `{"simple":4,"mysql":3}`). Includes form-addon sources when present (`gravity`, `formidable`, `forminator`)
- `chart_types` — map of chart `type` → count (e.g. `{"google_pie_chart":2}`)
- `skins` — map of skin slug → table count (e.g. `{"material":2,"light":1}`)
- `file_source_actions` — cumulative Apply counts for manual-table file import (`replaceTableData`, `addDataToTable`, `replaceTable`); written by the wpDataTables host into `wpdatatables_usage_file_source_actions`, read here at collect time
- `features` / `feature_metrics` — feature adoption flags and usage counts. Addon-related codes include:
  - count metrics (`feature_metrics.usage_count` when > 0): `masterDetail`, `cascadeFiltering`, `reportBuilderAddon` (reports linked to a wpDataTable), `reportBuilderStandalone` (reports with no table / variables only)
  - table options (always emit metrics): `wcag`, `indexColumn`
  - count metrics: `transformValue` (non-server-side tables with column transform value)
  - integrations: `webhooks` (count of tables with an enabled webhook), `publicApi` (flag: public REST API switched on in `wdtDeveloperSettings`), `publicApiKeys` (count of API keys while the API is on)
  - AI: `mcp` (flag: MCP for AI assistants is on), `angie` (flag: the Angie plugin is active and MCP is on), and count metrics of successful AI requests — `aiTableGenerator`, `aiChartSuggester`, `aiSqlAssistant`, `tabellaChat` — written by the wpDataTables host into `wpdatatables_usage_ai_actions`, read here at collect time
- `license`, `plugin_version`, `first_content_created_at`

For `ivyforms`, payment telemetry (`IvyFormsPaymentTelemetry`) adds counts only — amounts never leave the site:

- `payments_count` — all `ivyforms_payments` rows; `payment_forms_count` — forms with at least one succeeded payment
- `payment_statuses` — map of status → count (`succeeded`, `pending`, `failed`, `declined`, `refunded`, `disputed`, `orphaned`)
- `payment_methods` / `payment_currencies` — succeeded payments per gateway (`stripe`, `paypal`, `square`) and per ISO currency code
- `payments_by_month` — succeeded payments per `YYYY-MM` (site-local time) for the last 12 months, current month included
- `payment_gateway_modes` — connected gateways that keep a mode: `{"stripe":"live","paypal":"test"}` (Square keeps none)
- `features` — `stripe` / `paypal` / `square` when connected (`true` once a payment succeeded through it); `feature_metrics.<gateway>.usage_count` — succeeded payments, also for a gateway that is no longer connected

Payment rows carry no live/test flag, so every count includes test-mode payments. Without the payments table (installs from before payments) only the gateway keys are sent; when a payments query fails, nothing payment-related is sent.

For `ameliabooking`, `plugin_data` may include:

- `setup_method` — how the welcome setup was completed: `ai` (the AI welcome setup applied a plan, `ai.appliedPlanId` in the settings) or `manual` (the welcome wizard was finished, `activation.welcomeOnboardingOutcome` is `completed`). An applied AI plan wins; omitted when the setup was skipped or not finished

For `ameliastay`, `plugin_data` may include:

- `setup_method` — how the welcome setup was completed: `ai` (an AI plan was applied) or `manual` (the "Set up manually" form). Read from `ameliastay_ai.applied_plan_id`; omitted until a setup is applied
- `features` / `feature_metrics` — what the free plugin itself stores: `square` (its payment gateway: on, and an account and location chosen; payments counted), `taxes`, `taxInclusive`, `taxExclusive`, `taxCompound`, `fees`, `customAmenities`, `derivedRatePlans`, `restrictions` (minimum/maximum stay, closed to arrival or departure, stop-sell), `cancellationPolicies`. No access token or key is read
- `license` (`free`) and `license_activated` (`false`), unless an add-on answers

An add-on reports its own data through the `ameliastay_usage_add_on_data` filter (`AmeliaStayCollector::ADD_ON_DATA_FILTER`), which runs when a report is built:

```php
add_filter('ameliastay_usage_add_on_data', function (array $data, ?int $demoPropertyId): array {
    $data['license'] = 'professional';                       // a tier normalizeLicenseTier() knows, or it is left out
    $data['license_activated'] = true;
    $data['features']['coupons'] = true;                     // bool
    $data['feature_metrics']['stripe'] = ['usage_count' => 12]; // int

    return $data;
}, 10, 2);
```

Values of another type are dropped, and the free plugin's own keys cannot be replaced. Leave the demo property out of every count.

## License

This library is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later version (`GPL-2.0-or-later`).

It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the [LICENSE](LICENSE) file for the full text of the GNU General Public License, version 2.
