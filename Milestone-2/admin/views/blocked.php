<?php
/**
 * Backward-compatible direct link to the manual blocks list.
 * The calendar's Blocked Dates button is the primary entry point.
 *
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}
$calendar_args = array('page' => 'bbe-calendar');
if ($selected_property) {
    $calendar_args['property'] = $selected_property;
}
?>
<div class="wrap bbe-wrap">
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Blocked Dates', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub"><?php esc_html_e('Manage manual blocks on the calendar.', 'bluebird-booking'); ?></p>
        </div>
        <div class="bbe-head-actions">
            <a href="<?php echo esc_url(add_query_arg($calendar_args, admin_url('admin.php'))); ?>" class="bbe-btn bbe-btn-primary"><?php esc_html_e('Open calendar', 'bluebird-booking'); ?></a>
        </div>
    </div>
    <div class="bbe-card">
        <?php include BBE_PLUGIN_DIR . 'admin/views/partials/manual-blocks.php'; ?>
    </div>
</div>
