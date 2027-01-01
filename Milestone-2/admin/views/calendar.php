<?php
/**
 * Admin: availability calendar.
 *
 * @var int    $year
 * @var int    $month
 * @var object $property
 * @var array  $availability
 * @var array  $bookings
 * @var array  $blocked
 * @var array  $settings
 * @var array  $props
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$month_name = date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month)));
$prev_ts    = strtotime('-1 month', strtotime(sprintf('%04d-%02d-01', $year, $month)));
$next_ts    = strtotime('+1 month', strtotime(sprintf('%04d-%02d-01', $year, $month)));

$base_args = array('page' => 'bbe-calendar', 'property' => $property ? $property->id : 0);
$prev_args = array_merge($base_args, array('year' => gmdate('Y', $prev_ts), 'month' => gmdate('n', $prev_ts)));
$next_args = array_merge($base_args, array('year' => gmdate('Y', $next_ts), 'month' => gmdate('n', $next_ts)));
?>
<div class="wrap bbe-wrap">
    <?php $this->plugin->admin->render_header('bbe-calendar'); ?>
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Calendar', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub">
                <?php
                if ($property) {
                    printf(
                        /* translators: %s: suite name */
                        esc_html__('Managing availability for %s', 'bluebird-booking'),
                        '<strong>' . esc_html($property->name) . '</strong>'
                    );
                } else {
                    esc_html_e('Create a suite first, then block dates here.', 'bluebird-booking');
                }
                ?>
            </p>
        </div>
        <div class="bbe-head-actions">
            <?php if (count($props) > 1) : ?>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="bbe-inline-form">
                    <input type="hidden" name="page" value="bbe-calendar">
                    <input type="hidden" name="year" value="<?php echo esc_attr($year); ?>">
                    <input type="hidden" name="month" value="<?php echo esc_attr($month); ?>">
                    <select name="property" onchange="this.form.submit()" class="bbe-select">
                        <?php foreach ($props as $p) : ?>
                            <option value="<?php echo esc_attr($p->id); ?>" <?php selected($property ? $property->id : 0, $p->id); ?>><?php echo esc_html($p->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
            <button type="button" class="bbe-btn bbe-btn-ghost" id="bbe-manual-blocks-trigger" aria-haspopup="dialog" aria-controls="bbe-modal">
                <?php esc_html_e('Blocked dates', 'bluebird-booking'); ?>
            </button>
            <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-block-trigger" <?php disabled(!$property); ?>>
                <?php esc_html_e('Block dates', 'bluebird-booking'); ?>
            </button>
        </div>
    </div>

    <div class="bbe-card bbe-calendar-card">
        <div class="bbe-cal-toolbar">
            <a class="bbe-icon-btn" href="<?php echo esc_url(add_query_arg($prev_args, admin_url('admin.php'))); ?>" aria-label="<?php esc_attr_e('Previous month', 'bluebird-booking'); ?>">&larr;</a>
            <h2 id="bbe-cal-title"><?php echo esc_html($month_name); ?></h2>
            <a class="bbe-icon-btn" href="<?php echo esc_url(add_query_arg($next_args, admin_url('admin.php'))); ?>" aria-label="<?php esc_attr_e('Next month', 'bluebird-booking'); ?>">&rarr;</a>
        </div>

        <div class="bbe-legend">
            <span><i class="bbe-leg-approved"></i><?php esc_html_e('Approved', 'bluebird-booking'); ?></span>
            <span><i class="bbe-leg-pending"></i><?php esc_html_e('Pending', 'bluebird-booking'); ?></span>
            <span><i class="bbe-leg-blocked"></i><?php esc_html_e('Blocked', 'bluebird-booking'); ?></span>
            <span><i class="bbe-leg-available"></i><?php esc_html_e('Available', 'bluebird-booking'); ?></span>
        </div>

        <div id="bbe-cal-wrap" data-year="<?php echo esc_attr($year); ?>" data-month="<?php echo esc_attr($month); ?>" data-property="<?php echo esc_attr($property ? $property->id : 0); ?>">
            <?php include BBE_PLUGIN_DIR . 'admin/views/partials/calendar-grid.php'; ?>
        </div>
    </div>

    <?php if ($property) : ?>
        <div class="bbe-card bbe-create-panel">
            <h2><?php esc_html_e('Add a booking manually', 'bluebird-booking'); ?></h2>
            <p class="bbe-sub"><?php esc_html_e('For phone enquiries and walk-ins. Phone bookings do not email the guest unless you add one.', 'bluebird-booking'); ?></p>

            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Guest name', 'bluebird-booking'); ?></span>
                    <input type="text" id="bbe-new-name">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Email', 'bluebird-booking'); ?></span>
                    <input type="email" id="bbe-new-email" placeholder="guest@example.com">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Phone', 'bluebird-booking'); ?></span>
                    <input type="tel" id="bbe-new-phone">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
                    <input type="number" id="bbe-new-guests" min="1" value="2">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
                    <input type="date" id="bbe-new-in">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
                    <input type="date" id="bbe-new-out">
                </label>
            </div>

            <div class="bbe-form-actions">
                <input type="hidden" id="bbe-new-property" value="<?php echo esc_attr($property->id); ?>">
                <label class="bbe-toggle">
                    <input type="checkbox" id="bbe-new-approve" value="1">
                    <span><?php esc_html_e('Approve immediately', 'bluebird-booking'); ?></span>
                </label>
                <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-create-booking"><?php esc_html_e('Create booking', 'bluebird-booking'); ?></button>
            </div>
        </div>

        <div class="bbe-card bbe-block-panel" id="bbe-block-panel" hidden>
            <h2><?php esc_html_e('Block dates', 'bluebird-booking'); ?></h2>
            <p class="bbe-sub"><?php esc_html_e('Blocked dates are unavailable for booking on your website.', 'bluebird-booking'); ?></p>

            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('From', 'bluebird-booking'); ?></span>
                    <input type="date" id="bbe-block-start">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('To', 'bluebird-booking'); ?></span>
                    <input type="date" id="bbe-block-end">
                </label>
                <label class="bbe-field bbe-field-wide">
                    <span><?php esc_html_e('Reason (private)', 'bluebird-booking'); ?></span>
                    <input type="text" id="bbe-block-reason" placeholder="<?php esc_attr_e('Maintenance, owner stay…', 'bluebird-booking'); ?>">
                </label>
            </div>

            <div class="bbe-form-actions">
                <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-block-save"><?php esc_html_e('Block these dates', 'bluebird-booking'); ?></button>
                <button type="button" class="bbe-btn bbe-btn-ghost" id="bbe-block-cancel"><?php esc_html_e('Cancel', 'bluebird-booking'); ?></button>
                <span class="bbe-result" id="bbe-block-result"></span>
            </div>
        </div>
    <?php endif; ?>
</div>

<div id="bbe-modal" class="bbe-modal bbe-manual-modal" data-persistent="1" hidden>
    <div class="bbe-modal-backdrop" data-bbe-close></div>
    <div class="bbe-modal-panel" role="dialog" aria-modal="true" aria-labelledby="bbe-manual-blocks-title">
        <button type="button" class="bbe-modal-x" data-bbe-close aria-label="<?php esc_attr_e('Close', 'bluebird-booking'); ?>">&times;</button>
        <div id="bbe-modal-body">
            <?php include BBE_PLUGIN_DIR . 'admin/views/partials/manual-blocks.php'; ?>
        </div>
    </div>
</div>
