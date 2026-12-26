<?php
/**
 * Manual blocks shared by the calendar modal and the legacy bookmarked page.
 *
 * @var array $manual_blocks
 * @var array $props
 * @var array $settings
 * @var int   $selected_property
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}

$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
$prop_names = array();
foreach ($props as $p) {
    $prop_names[(int) $p->id] = $p->name;
}
$selected_property = isset($prop_names[(int) $selected_property]) ? (int) $selected_property : 0;
$visible_count = 0;
foreach ($manual_blocks as $block) {
    if (!$selected_property || (int) $block->property_id === $selected_property) {
        $visible_count++;
    }
}
?>
<div class="bbe-manual-blocks">
    <h2 id="bbe-manual-blocks-title"><?php esc_html_e('Blocked Dates', 'bluebird-booking'); ?></h2>
    <p class="bbe-sub">
        <?php esc_html_e('Only dates manually blocked on this website are listed here. Manage imported dates in iCal Sync.', 'bluebird-booking'); ?>
    </p>

    <?php if (!empty($props)) : ?>
        <label class="bbe-field bbe-manual-filter">
            <span><?php esc_html_e('Suite', 'bluebird-booking'); ?></span>
            <select id="bbe-manual-blocks-filter">
                <option value="0"><?php esc_html_e('All suites', 'bluebird-booking'); ?></option>
                <?php foreach ($props as $p) : ?>
                    <option value="<?php echo esc_attr($p->id); ?>" <?php selected($selected_property, $p->id); ?>><?php echo esc_html($p->name); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endif; ?>

    <div class="bbe-manual-table-wrap" id="bbe-manual-table-wrap" role="region" aria-label="<?php esc_attr_e('Manually blocked dates', 'bluebird-booking'); ?>" tabindex="0"<?php echo $visible_count ? '' : ' hidden'; ?>>
        <table class="bbe-table" id="bbe-manual-blocks-table">
            <thead>
                <tr>
                    <th><?php esc_html_e('Suite', 'bluebird-booking'); ?></th>
                    <th><?php esc_html_e('From', 'bluebird-booking'); ?></th>
                    <th><?php esc_html_e('To', 'bluebird-booking'); ?></th>
                    <th class="bbe-ta-c"><?php esc_html_e('Nights', 'bluebird-booking'); ?></th>
                    <th><?php esc_html_e('Reason', 'bluebird-booking'); ?></th>
                    <th><span class="screen-reader-text"><?php esc_html_e('Actions', 'bluebird-booking'); ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($manual_blocks as $block) :
                    $nights = (int) (new DateTime($block->start_date))->diff(new DateTime($block->end_date))->days;
                    $is_hidden = $selected_property && (int) $block->property_id !== $selected_property;
                    ?>
                    <tr data-id="<?php echo esc_attr($block->id); ?>" data-property="<?php echo esc_attr($block->property_id); ?>"<?php echo $is_hidden ? ' hidden' : ''; ?>>
                        <td><?php echo esc_html(isset($prop_names[(int) $block->property_id]) ? $prop_names[(int) $block->property_id] : '—'); ?></td>
                        <td><?php echo esc_html(date_i18n($date_format, strtotime($block->start_date))); ?></td>
                        <td><?php echo esc_html(date_i18n($date_format, strtotime($block->end_date))); ?></td>
                        <td class="bbe-ta-c"><?php echo esc_html($nights); ?></td>
                        <td class="bbe-muted"><?php echo esc_html($block->reason !== '' ? $block->reason : '—'); ?></td>
                        <td class="bbe-ta-r"><button type="button" class="bbe-btn bbe-btn-sm bbe-btn-ghost bbe-btn-unblock" data-id="<?php echo esc_attr($block->id); ?>"><?php esc_html_e('Remove', 'bluebird-booking'); ?></button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="bbe-manual-empty" id="bbe-manual-blocks-empty" role="status"<?php echo $visible_count ? ' hidden' : ''; ?>><?php esc_html_e('No manually blocked dates for this selection.', 'bluebird-booking'); ?></p>
</div>
