<?php

defined('ABSPATH') or die('No script kiddies please!');

/** @var \Melograno\UsageTracker\Collectors\ConsentNoticeCollectorInterface $usageTrackingCollector */
$usageTrackingCollector = $usageTrackingCollector ?? null;
$usageTrackingAjaxPrefix = $usageTrackingCollector !== null
    ? $usageTrackingCollector->getConsentNoticeAjaxPrefix()
    : 'amelia';
$usageTrackingConsentNonce = wp_create_nonce($usageTrackingAjaxPrefix . '_usage_tracking_consent');
?>
<div class="am-usage-tracking-banner" role="region" aria-label="<?php esc_attr_e('Usage tracking notice', 'wpamelia'); ?>">
    <div class="am-usage-tracking-banner__bar" aria-hidden="true"></div>

    <div class="am-usage-tracking-banner__inner">
        <div class="am-usage-tracking-banner__brand">
            <img
                src="<?php echo esc_url(AMELIA_URL . 'public/img/amelia-logo-admin-icon.svg'); ?>"
                alt="<?php esc_attr_e('Amelia', 'wpamelia'); ?>"
                width="32"
                height="32"
            />
        </div>

        <div class="am-usage-tracking-banner__content">
            <p class="am-usage-tracking-banner__title">
                <?php echo esc_html(\AmeliaBooking\Infrastructure\WP\Translations\BackendStrings::get('improve_amelia')); ?>
            </p>
            <p class="am-usage-tracking-banner__description">
                <?php echo esc_html(\AmeliaBooking\Infrastructure\WP\Translations\BackendStrings::get('usage_tracking_description')); ?>
            </p>
            <div class="am-usage-tracking-banner__actions">
                <button type="button" class="am-usage-tracking-banner__enable">
                    <?php echo esc_html(\AmeliaBooking\Infrastructure\WP\Translations\BackendStrings::get('improve_plugin')); ?>
                </button>
                <a
                    class="am-usage-tracking-banner__learn-more"
                    href="https://wpamelia.com/usage-data-privacy/"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?php echo esc_html(\AmeliaBooking\Infrastructure\WP\Translations\BackendStrings::get('learn_more')); ?>
                </a>
            </div>
        </div>

        <button type="button" class="am-usage-tracking-banner__dismiss" aria-label="<?php esc_attr_e('Dismiss this notice.', 'wpamelia'); ?>">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
</div>
<script>
    (function ($) {
        $(function () {
            var $banner = $('.am-usage-tracking-banner');

            $banner.find('.am-usage-tracking-banner__dismiss').on('click', function (e) {
                e.preventDefault();

                $.post(ajaxurl, {
                    action: '<?php echo esc_js($usageTrackingAjaxPrefix); ?>_dismiss_usage_tracking_notice',
                    _ajax_nonce: '<?php echo esc_js($usageTrackingConsentNonce); ?>'
                }).done(function () {
                    $banner.slideUp('fast');
                });
            });

            $banner.find('.am-usage-tracking-banner__enable').on('click', function (e) {
                e.preventDefault();

                $.post(ajaxurl, {
                    action: '<?php echo esc_js($usageTrackingAjaxPrefix); ?>_enable_usage_tracking',
                    _ajax_nonce: '<?php echo esc_js($usageTrackingConsentNonce); ?>'
                }).done(function () {
                    $banner.slideUp('fast');
                });
            });
        });
    })(jQuery);
</script>
