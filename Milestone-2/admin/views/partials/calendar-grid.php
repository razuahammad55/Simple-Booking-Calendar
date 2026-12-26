<?php
/**
 * Admin: calendar month grid.
 *
 * @var int   $year
 * @var int   $month
 * @var array $availability
 * @var array $bookings
 * @var array $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!isset($year))  { $year = intval(current_time('Y')); }
if (!isset($month)) { $month = intval(current_time('n')); }

$first_day_of_week = intval(isset($settings['first_day_of_week']) ? $settings['first_day_of_week'] : 0);
$day_names = array(
    __('Sun', 'bluebird-booking'),
    __('Mon', 'bluebird-booking'),
    __('Tue', 'bluebird-booking'),
    __('Wed', 'bluebird-booking'),
    __('Thu', 'bluebird-booking'),
    __('Fri', 'bluebird-booking'),
    __('Sat', 'bluebird-booking'),
);

$ordered = array();
for ($i = 0; $i < 7; $i++) {
    $ordered[] = $day_names[($first_day_of_week + $i) % 7];
}

$first_ts      = strtotime(sprintf('%04d-%02d-01 00:00:00', $year, $month));
$total_days    = intval(gmdate('t', $first_ts));
$start_wday    = intval(gmdate('w', $first_ts));
$leading_blanks = ($start_wday - $first_day_of_week + 7) % 7;
$today         = current_time('Y-m-d');

$booking_map = array();
if (!empty($bookings)) {
    foreach ($bookings as $b) {
        $booking_map[(int) $b->id] = $b;
    }
}

?>
<table class="bbe-grid">
    <thead>
        <tr>
            <?php foreach ($ordered as $label) : ?>
                <th><?php echo esc_html($label); ?></th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
        <?php
        $row = array();
        for ($i = 0; $i < $leading_blanks; $i++) {
            $row[] = '<td class="bbe-cell bbe-cell-empty"></td>';
        }

        for ($day = 1; $day <= $total_days; $day++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $info = isset($availability[$date]) ? $availability[$date] : array('status' => 'available', 'booking_id' => null, 'label' => '');

            $classes = array('bbe-cell');
            $label   = '';
            $tag     = '';

            switch ($info['status']) {
                case 'approved':
                    $classes[] = 'is-approved';
                    $tag = __('Booked', 'bluebird-booking');
                    if ($info['booking_id'] && isset($booking_map[(int) $info['booking_id']])) {
                        $bk    = $booking_map[(int) $info['booking_id']];
                        $label = $bk->guest_name . ' · ' . $bk->booking_reference;
                    }
                    break;

                case 'pending':
                    $classes[] = 'is-pending';
                    $tag = __('Requested', 'bluebird-booking');
                    if ($info['booking_id'] && isset($booking_map[(int) $info['booking_id']])) {
                        $bk    = $booking_map[(int) $info['booking_id']];
                        $label = $bk->guest_name . ' · ' . $bk->booking_reference;
                    }
                    break;

                case 'blocked':
                    $classes[] = 'is-blocked';
                    $tag = __('Blocked', 'bluebird-booking');
                    $label = $info['label'];
                    break;

                case 'past':
                    $classes[] = 'is-past';
                    break;

                default:
                    $classes[] = 'is-available';
            }

            if ($date === $today) {
                $classes[] = 'is-today';
            }

            // Availability intentionally marks past/out-of-horizon dates first.
            // Overlay names for the admin without altering that shared engine.
            $day_sources = array();
            foreach ((array) $imported_sources as $source) {
                $last = $source['end'] > $source['start'] ? $source['end'] : $source['start'];
                if ($date < $source['start'] || $date > $last || ($turnover && $date === $last)) {
                    continue;
                }
                if (!in_array($source['label'], $day_sources, true)) {
                    $day_sources[] = $source['label'];
                }
            }

            $title = $tag !== '' ? $tag . ($label !== '' ? ' — ' . $label : '') : '';
            if ($day_sources) {
                $source_title = sprintf(__('Imported: %s', 'bluebird-booking'), implode(', ', $day_sources));
                $title .= ($title !== '' ? ' — ' : '') . $source_title;
            }

            $row[] = '<td class="' . esc_attr(implode(' ', $classes)) . '" data-date="' . esc_attr($date) . '" title="' . esc_attr($title) . '">'
                . '<span class="bbe-cell-num">' . esc_html($day) . '</span>'
                . ($tag !== '' ? '<span class="bbe-cell-tag">' . esc_html($tag) . '</span>' : '')
                . ($day_sources ? '<span class="bbe-cell-sources">' . esc_html(implode(' · ', $day_sources)) . '</span>' : '')
                . '</td>';

            if (count($row) === 7) {
                echo '<tr>' . implode('', $row) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* above.
                $row = array();
            }
        }

        if (!empty($row)) {
            while (count($row) < 7) {
                $row[] = '<td class="bbe-cell bbe-cell-empty"></td>';
            }
            echo '<tr>' . implode('', $row) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* above.
        }
        ?>
    </tbody>
</table>
