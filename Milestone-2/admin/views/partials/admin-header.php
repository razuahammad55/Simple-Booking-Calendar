<?php
/**
 * Shared Bluebird admin header and page navigation.
 *
 * @var string $active_page
 * @var string $gradient_from
 * @var string $gradient_to
 * @var string $description
 * @var bool   $has_import
 * @var int|null $sync_age
 * @var string $sync_label
 * @var int    $pending_count
 * @var array  $tabs
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}
$sync_description = $has_import
    ? __('Shows the most recent successful import, if any. Individual calendars may be paused or need attention.', 'bluebird-booking')
    : __('No calendar import is configured.', 'bluebird-booking');
?>
<header class="bbe-admin-header" style="--bbe-header-from: <?php echo esc_attr($gradient_from); ?>; --bbe-header-to: <?php echo esc_attr($gradient_to); ?>;">
    <div class="bbe-admin-brand">
        <span class="bbe-admin-brand-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                <path d="M4.5 20V8L12 4l7.5 4v12H4.5Z M9.5 20v-6h5v6 M8.5 9.5h.01 M15.5 9.5h.01" />
            </svg>
        </span>
        <div class="bbe-admin-brand-copy">
            <div class="bbe-admin-brand-line">
                <span class="bbe-admin-brand-name"><?php echo esc_html(BBE_BRAND); ?></span>
                <span class="bbe-admin-version"><?php echo esc_html(sprintf(__('v%s', 'bluebird-booking'), BBE_VERSION)); ?></span>
            </div>
            <?php if ($description !== '') : ?>
                <p class="bbe-admin-description"><?php echo esc_html($description); ?></p>
            <?php endif; ?>
        </div>
    </div>
    <div class="bbe-admin-header-actions">
        <span class="bbe-admin-sync <?php echo $has_import ? 'is-configured' : 'is-empty'; ?>" role="status" aria-live="polite" title="<?php echo esc_attr($sync_description); ?>"<?php if ($sync_age !== null) : ?> data-sync-age="<?php echo esc_attr($sync_age); ?>"<?php endif; ?>>
            <span class="bbe-admin-sync-dot" aria-hidden="true"></span>
            <span class="bbe-admin-sync-text"><?php echo esc_html($sync_label); ?></span>
            <span class="screen-reader-text"><?php echo ' ' . esc_html($sync_description); ?></span>
        </span>
        <a class="bbe-admin-manage" href="<?php echo esc_url(admin_url('edit.php?post_type=' . BBE_POST_TYPE)); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M13 5h6v6M19 5l-9 9M18 13v5H6V6h5" /></svg>
            <?php esc_html_e('Manage Suites', 'bluebird-booking'); ?>
        </a>
    </div>
</header>
<nav class="bbe-admin-nav" aria-label="<?php echo esc_attr(sprintf(__('%s navigation', 'bluebird-booking'), BBE_BRAND)); ?>">
    <?php foreach ($tabs as $page => $label) : ?>
        <a class="bbe-admin-nav-link <?php echo $page === $active_page ? 'is-current' : ''; ?>" href="<?php echo esc_url(add_query_arg('page', $page, admin_url('admin.php'))); ?>" <?php echo $page === $active_page ? 'aria-current="page"' : ''; ?>>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <?php if ($page === 'bbe-bookings') : ?>
                    <path d="M4.5 5.5h15v13h-15z M4.5 14h4l1.5 2h4l1.5-2h4" />
                <?php elseif ($page === 'bbe-calendar') : ?>
                    <rect x="4.5" y="6" width="15" height="13.5" rx="1.5" /><path d="M8 4v4 M16 4v4 M4.5 10h15 M8 13h.01 M12 13h.01 M16 13h.01 M8 16.5h.01 M12 16.5h.01" />
                <?php elseif ($page === 'bbe-calendar-sync') : ?>
                    <path d="M19 8a7 7 0 0 0-11-2L6 8 M6 4v4h4 M5 16a7 7 0 0 0 11 2l2-2 M18 20v-4h-4" />
                <?php else : ?>
                    <path d="M4 7h10 M18 7h2 M4 12h3 M11 12h9 M4 17h8 M16 17h4 M14 5v4 M7 10v4 M12 15v4" />
                <?php endif; ?>
            </svg>
            <span><?php echo esc_html($label); ?></span>
            <?php if ($page === 'bbe-bookings' && $pending_count > 0) : ?>
                <?php
                // Keep the badge compact on narrow screens; the complete count
                // remains available to screen readers and on the bookings page.
                $visible_count = $pending_count > 99 ? sprintf(__('%s+', 'bluebird-booking'), number_format_i18n(99)) : number_format_i18n($pending_count);
                ?>
                <span class="bbe-admin-nav-count" aria-hidden="true"><?php echo esc_html($visible_count); ?></span>
                <span class="screen-reader-text"><?php
                    /* translators: %s: number of bookings awaiting review. */
                    echo esc_html(sprintf(_n(', %s booking awaiting review', ', %s bookings awaiting review', $pending_count, 'bluebird-booking'), number_format_i18n($pending_count)));
                ?></span>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</nav>
