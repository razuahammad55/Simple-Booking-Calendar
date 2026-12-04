<?php
/**
 * Admin: blocked dates list.
 *
 * @var array $blocked_dates
 * @var array $props
 * @var array $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
$prop_names  = array();
foreach ($props as $p) {
    $prop_names[(int) $p->id] = $p->name;
}

$current = isset($_GET['property']) ? intval($_GET['property']) : 0;
?>
<div class="wrap bbe-wrap">
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Blocked Dates', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub"><?php esc_html_e('Manual blocks and dates imported from Airbnb / VRBO.', 'bluebird-booking'); ?></p>
        </div>
        <div class="bbe-head-actions">
            <a href="<?php echo esc_url(admin_url('admin.php?page=bbe-calendar' . ($current ? '&property=' . $current : ''))); ?>" class="bbe-btn bbe-btn-primary"><?php esc_html_e('Block dates', 'bluebird-booking'); ?></a>
        </div>
    </div>

    <?php if (count($props) > 1) : ?>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="bbe-filters bbe-filters-slim">
            <input type="hidden" name="page" value="bbe-blocked">
            <label class="bbe-field">
                <span><?php esc_html_e('Suite', 'bluebird-booking'); ?></span>
                <select name="property" onchange="this.form.submit()">
                    <option value="0"><?php esc_html_e('All suites', 'bluebird-booking'); ?></option>
                    <?php foreach ($props as $p) : ?>
                        <option value="<?php echo esc_attr($p->id); ?>" <?php selected($current, $p->id); ?>><?php echo esc_html($p->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </form>
    <?php endif; ?>

    <div class="bbe-card">
        <?php if (empty($blocked_dates)) : ?>
            <div class="bbe-empty">
                <span class="dashicons dashicons-lock"></span>
                <h3><?php esc_html_e('Nothing blocked', 'bluebird-booking'); ?></h3>
                <p><?php esc_html_e('Use the calendar to block dates for maintenance or owner stays.', 'bluebird-booking'); ?></p>
            </div>
        <?php else : ?>
            <table class="bbe-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Suite', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('From', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('To', 'bluebird-booking'); ?></th>
                        <th class="bbe-ta-c"><?php esc_html_e('Nights', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Source', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Reason', 'bluebird-booking'); ?></th>
                        <th class="bbe-ta-r"><?php esc_html_e('', 'bluebird-booking'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($blocked_dates as $block) :
                        $nights = (int) (new DateTime($block->start_date))->diff(new DateTime($block->end_date))->days;
                        $is_imported = strpos($block->source, 'ical:') === 0;
                        ?>
                        <tr data-id="<?php echo esc_attr($block->id); ?>">
                            <td><?php echo esc_html(isset($prop_names[(int) $block->property_id]) ? $prop_names[(int) $block->property_id] : '—'); ?></td>
                            <td><?php echo esc_html(date_i18n($date_format, strtotime($block->start_date))); ?></td>
                            <td><?php echo esc_html(date_i18n($date_format, strtotime($block->end_date))); ?></td>
                            <td class="bbe-ta-c"><?php echo esc_html($nights); ?></td>
                            <td>
                                <?php if ($is_imported) : ?>
                                    <span class="bbe-status bbe-status-approved"><?php esc_html_e('Imported', 'bluebird-booking'); ?></span>
                                <?php else : ?>
                                    <span class="bbe-status bbe-status-cancelled"><?php esc_html_e('Manual', 'bluebird-booking'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="bbe-muted"><?php echo esc_html($block->reason !== '' ? $block->reason : '—'); ?></td>
                            <td class="bbe-ta-r">
                                <?php if ($is_imported) : ?>
                                    <span class="bbe-muted" title="<?php esc_attr_e('Managed by the connected calendar', 'bluebird-booking'); ?>">&mdash;</span>
                                <?php else : ?>
                                    <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-quiet bbe-btn-unblock" data-id="<?php echo esc_attr($block->id); ?>"><?php esc_html_e('Remove', 'bluebird-booking'); ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
