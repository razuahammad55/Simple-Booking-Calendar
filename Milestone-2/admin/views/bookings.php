<?php
/**
 * Admin: bookings list.
 *
 * @var array  $result   Bookings query result.
 * @var array  $args     Query args.
 * @var array  $settings Settings array.
 * @var array  $props    Properties.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
$currency    = !empty($settings['currency_symbol']) ? $settings['currency_symbol'] : '$';
$statuses    = array(
    ''          => __('All statuses', 'bluebird-booking'),
    'pending'   => __('Pending', 'bluebird-booking'),
    'approved'  => __('Approved', 'bluebird-booking'),
    'rejected'  => __('Rejected', 'bluebird-booking'),
    'cancelled' => __('Cancelled', 'bluebird-booking'),
);

$prop_names = array();
$prop_posts = array();
foreach ($props as $p) {
    $prop_names[(int) $p->id] = $p->name;
    $prop_posts[(int) $p->id] = (int) $p->post_id;
}

$pending_count = $result['pending_count'];
$has_filters = $args['search'] !== '' || $args['status'] !== '' || $args['property_id']
    || $args['date_from'] !== '' || $args['date_to'] !== '';
?>
<div class="wrap bbe-wrap">
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Bookings', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub">
                <?php
                printf(
                    /* translators: %d: total bookings */
                    esc_html(_n('%d reservation request', '%d reservation requests', intval($result['total']), 'bluebird-booking')),
                    intval($result['total'])
                );
                ?>
                <?php if ($pending_count) : ?>
                    <span class="bbe-pill bbe-pill-warn"><?php echo esc_html(sprintf(_n('%d awaiting review', '%d awaiting review', $pending_count, 'bluebird-booking'), $pending_count)); ?></span>
                <?php endif; ?>
            </p>
        </div>
        <div class="bbe-head-actions">
            <a href="<?php echo esc_url(admin_url('post-new.php?post_type=' . BBE_POST_TYPE)); ?>" class="bbe-btn bbe-btn-ghost"><?php esc_html_e('Manage suites', 'bluebird-booking'); ?></a>
            <a href="<?php echo esc_url(admin_url('admin.php?page=bbe-calendar')); ?>" class="bbe-btn bbe-btn-primary"><?php esc_html_e('Open calendar', 'bluebird-booking'); ?></a>
        </div>
    </div>

    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="bbe-filters bbe-bookings-filters">
        <input type="hidden" name="page" value="bbe-bookings">

        <div class="bbe-filter-grid">
            <label class="bbe-field">
                <span><?php esc_html_e('Search', 'bluebird-booking'); ?></span>
                <input type="search" name="s" value="<?php echo esc_attr($args['search']); ?>" placeholder="<?php esc_attr_e('Name, email, reference…', 'bluebird-booking'); ?>">
            </label>

            <label class="bbe-field">
                <span><?php esc_html_e('Status', 'bluebird-booking'); ?></span>
                <select name="status">
                    <?php foreach ($statuses as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($args['status'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="bbe-field">
                <span><?php esc_html_e('Suite', 'bluebird-booking'); ?></span>
                <select name="property">
                    <option value="0"><?php esc_html_e('All suites', 'bluebird-booking'); ?></option>
                    <?php foreach ($props as $p) : ?>
                        <option value="<?php echo esc_attr($p->id); ?>" <?php selected($args['property_id'], $p->id); ?>><?php echo esc_html($p->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="bbe-field">
                <span><?php esc_html_e('From', 'bluebird-booking'); ?></span>
                <input type="date" name="date_from" value="<?php echo esc_attr($args['date_from']); ?>">
            </label>

            <label class="bbe-field">
                <span><?php esc_html_e('To', 'bluebird-booking'); ?></span>
                <input type="date" name="date_to" value="<?php echo esc_attr($args['date_to']); ?>">
            </label>

            <div class="bbe-field bbe-field-actions">
                <button type="submit" class="bbe-btn bbe-btn-primary"><?php esc_html_e('Filter', 'bluebird-booking'); ?></button>
                <a href="<?php echo esc_url(admin_url('admin.php?page=bbe-bookings')); ?>" class="bbe-btn bbe-btn-ghost"><?php esc_html_e('Reset', 'bluebird-booking'); ?></a>
            </div>
        </div>
    </form>

    <div class="bbe-card">
        <?php if (empty($result['bookings'])) : ?>
            <div class="bbe-empty">
                <span class="dashicons dashicons-calendar"></span>
                <?php if ($has_filters) : ?>
                    <h3><?php esc_html_e('No bookings found', 'bluebird-booking'); ?></h3>
                    <p><?php esc_html_e('Try changing your filters.', 'bluebird-booking'); ?></p>
                <?php else : ?>
                    <h3><?php esc_html_e('No bookings yet', 'bluebird-booking'); ?></h3>
                    <p><?php esc_html_e('Reservation requests submitted through your website will appear here.', 'bluebird-booking'); ?></p>
                <?php endif; ?>
            </div>
        <?php else : ?>
            <table class="bbe-table bbe-bookings-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Reference', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Guest', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Suite', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Dates', 'bluebird-booking'); ?></th>
                        <th class="bbe-ta-c"><?php esc_html_e('Guests', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Status', 'bluebird-booking'); ?></th>
                        <th><?php esc_html_e('Received', 'bluebird-booking'); ?></th>
                        <th class="bbe-ta-r"><?php esc_html_e('Actions', 'bluebird-booking'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($result['bookings'] as $b) : ?>
                        <tr data-id="<?php echo esc_attr($b->id); ?>" class="bbe-booking-row">
                            <td><span class="bbe-ref"><?php echo esc_html($b->booking_reference); ?></span></td>
                            <td>
                                <strong><?php echo esc_html($b->guest_name); ?></strong>
                                <div class="bbe-muted">
                                    <a href="mailto:<?php echo esc_attr($b->guest_email); ?>"><?php echo esc_html($b->guest_email); ?></a>
                                </div>
                                <?php if (!empty($b->guest_phone)) : ?>
                                    <div class="bbe-muted"><?php echo esc_html($b->guest_phone); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html(isset($prop_names[(int) $b->property_id]) ? $prop_names[(int) $b->property_id] : '—'); ?></td>
                            <td>
                                <span class="bbe-date"><?php echo esc_html(date_i18n($date_format, strtotime($b->check_in))); ?></span>
                                <span class="bbe-date-arrow">→</span>
                                <span class="bbe-date"><?php echo esc_html(date_i18n($date_format, strtotime($b->check_out))); ?></span>
                                <?php
                                $nights = (int) (new DateTime($b->check_in))->diff(new DateTime($b->check_out))->days;
                                $nights_label = sprintf(
                                    /* translators: %d: nights */
                                    _n('%d night', '%d nights', $nights, 'bluebird-booking'),
                                    $nights
                                );
                                // Display the current rate without recording a booking-time price.
                                $post_id = isset($prop_posts[(int) $b->property_id]) ? $prop_posts[(int) $b->property_id] : 0;
                                $raw_rate = $post_id ? get_post_meta($post_id, BBE_CPT::META_RATE, true) : '';
                                $has_rate = $raw_rate !== '' && is_numeric($raw_rate)
                                    && is_finite((float) $raw_rate) && (float) $raw_rate >= 0;
                                if ($has_rate) {
                                    $rate = round((float) $raw_rate, 2);
                                    $total = round($rate * $nights, 2);
                                    $has_rate = is_finite($total);
                                }
                                ?>
                                <div class="bbe-muted">
                                    <?php if ($has_rate) : ?>
                                        <?php
                                        $rate_display = $currency . number_format_i18n($rate, fmod($rate, 1) === 0.0 ? 0 : 2);
                                        $total_display = $currency . number_format_i18n($total, fmod($total, 1) === 0.0 ? 0 : 2);
                                        echo esc_html(sprintf(
                                            /* translators: 1: nights, 2: nightly rate, 3: total */
                                            __('%1$s × %2$s/night = %3$s', 'bluebird-booking'),
                                            $nights_label,
                                            $rate_display,
                                            $total_display
                                        ));
                                        ?>
                                    <?php else : ?>
                                        <?php echo esc_html($nights_label); ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="bbe-ta-c"><?php echo esc_html($b->guest_count); ?></td>
                            <td>
                                <span class="bbe-status bbe-status-<?php echo esc_attr($b->status); ?>"><?php echo esc_html(ucfirst($b->status)); ?></span>
                                <?php if (!empty($b->source) && $b->source !== 'website') : ?>
                                    <div class="bbe-muted"><?php echo esc_html(ucfirst($b->source)); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="bbe-muted"><?php echo esc_html($this->format_booking_received($b, 'M j, Y')); ?></td>
                            <td class="bbe-ta-r bbe-actions-cell">
                                <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-ghost bbe-btn-view" data-id="<?php echo esc_attr($b->id); ?>">
                                    <span class="bbe-view-label"><?php esc_html_e('View', 'bluebird-booking'); ?></span>
                                    <span class="bbe-view-loading"><?php esc_html_e('Loading…', 'bluebird-booking'); ?></span>
                                </button>
                                <?php if ($b->status === 'pending') : ?>
                                    <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-primary bbe-btn-approve" data-id="<?php echo esc_attr($b->id); ?>"><?php esc_html_e('Approve', 'bluebird-booking'); ?></button>
                                    <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-danger bbe-btn-reject" data-id="<?php echo esc_attr($b->id); ?>"><?php esc_html_e('Decline', 'bluebird-booking'); ?></button>
                                <?php elseif ($b->status === 'approved') : ?>
                                    <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-danger bbe-btn-cancel" data-id="<?php echo esc_attr($b->id); ?>"><?php esc_html_e('Cancel', 'bluebird-booking'); ?></button>
                                <?php else : ?>
                                    <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-ghost bbe-btn-approve" data-id="<?php echo esc_attr($b->id); ?>"><?php esc_html_e('Reinstate', 'bluebird-booking'); ?></button>
                                <?php endif; ?>
                                <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-quiet bbe-btn-delete" data-id="<?php echo esc_attr($b->id); ?>" title="<?php esc_attr_e('Delete', 'bluebird-booking'); ?>">&times;</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <?php if ($result['total'] >= $args['per_page']) : ?>
        <nav class="bbe-pagination" aria-label="<?php esc_attr_e('Booking pages', 'bluebird-booking'); ?>">
            <span class="bbe-pagination-count">
                <?php
                $first = ($result['paged'] - 1) * $args['per_page'] + 1;
                $last = min($result['paged'] * $args['per_page'], $result['total']);
                printf(
                    /* translators: 1: first booking, 2: last booking, 3: total bookings. */
                    esc_html(_n('Showing %1$s–%2$s of %3$s booking', 'Showing %1$s–%2$s of %3$s bookings', $result['total'], 'bluebird-booking')),
                    esc_html(number_format_i18n($first)),
                    esc_html(number_format_i18n($last)),
                    esc_html(number_format_i18n($result['total']))
                );
                ?>
            </span>
            <?php if ($result['pages'] > 1) : ?>
                <?php
                // Explicitly keep the active filters and sort on every link.
                $pagination_base = add_query_arg(rawurlencode_deep(array(
                    'page'      => 'bbe-bookings',
                    'status'    => $args['status'],
                    's'         => $args['search'],
                    'property'  => $args['property_id'],
                    'date_from' => $args['date_from'],
                    'date_to'   => $args['date_to'],
                    'orderby'   => $args['orderby'],
                    'order'     => $args['order'],
                )), admin_url('admin.php')) . '%_%';
                // Older WordPress versions strip aria-current from post HTML.
                // Keep that core pagination attribute for screen-reader users.
                $allowed_pagination_html = wp_kses_allowed_html('post');
                $allowed_pagination_html['span']['aria-current'] = true;
                echo wp_kses(paginate_links(array(
                    'base'      => $pagination_base,
                    'format'    => '&paged=%#%',
                    'current'   => $result['paged'],
                    'total'     => $result['pages'],
                    'prev_text' => '&larr; ' . esc_html__('Previous', 'bluebird-booking'),
                    'next_text' => esc_html__('Next', 'bluebird-booking') . ' &rarr;',
                    'type'      => 'list',
                )), $allowed_pagination_html);
                ?>
            <?php else : ?>
                <ul class="page-numbers"><li><span class="page-numbers current" aria-current="page">1</span></li></ul>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</div>

<div id="bbe-modal" class="bbe-modal" hidden>
    <div class="bbe-modal-backdrop" data-bbe-close></div>
    <div class="bbe-modal-panel" role="dialog" aria-modal="true">
        <button type="button" class="bbe-modal-x" data-bbe-close aria-label="<?php esc_attr_e('Close', 'bluebird-booking'); ?>">&times;</button>
        <div id="bbe-modal-body"></div>
    </div>
</div>
