<?php
/**
 * Frontend: calendar month grid.
 *
 * @var int   $year
 * @var int   $month
 * @var array $availability
 * @var array $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!isset($year))  { $year = intval(current_time('Y')); }
if (!isset($month)) { $month = intval(current_time('n')); }

if (!isset($settings)) {
    $settings = get_option('bbe_settings', array());
}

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

$first_ts       = strtotime(sprintf('%04d-%02d-01 00:00:00', $year, $month));
$total_days     = intval(gmdate('t', $first_ts));
$start_wday     = intval(gmdate('w', $first_ts));
$leading_blanks = ($start_wday - $first_day_of_week + 7) % 7;
$today          = current_time('Y-m-d');
?>
<table class="bbe-calendar" role="grid">
    <thead>
        <tr>
            <?php foreach ($ordered as $index => $label) : ?>
                <th scope="col"><?php echo esc_html($label); ?></th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
        <?php
        $cells = array();

        // Leading days borrowed from the previous month, shown greyed so the
        // first week reads as a real week (matches the approved design).
        if ($leading_blanks > 0) {
            $prev_month_ts = strtotime(sprintf('%04d-%02d-01', $year, $month) . ' -1 month');
            $prev_total    = intval(gmdate('t', $prev_month_ts));
            $prev_month    = intval(gmdate('n', $prev_month_ts));
            $prev_year     = intval(gmdate('Y', $prev_month_ts));

            for ($i = $leading_blanks; $i > 0; $i--) {
                $num  = $prev_total - $i + 1;
                $date = sprintf('%04d-%02d-%02d', $prev_year, $prev_month, $num);

                $cells[] = '<td class="bbe-cal-cell is-past is-muted" data-date="' . esc_attr($date) . '" aria-hidden="true">'
                    . '<span class="bbe-day">' . esc_html($num) . '</span></td>';
            }
        }

        for ($day = 1; $day <= $total_days; $day++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $info = isset($availability[$date]) ? $availability[$date] : array('status' => 'available', 'available' => true, 'past' => false);

            $classes = array('bbe-cal-cell');

            switch ($info['status']) {
                case 'available':
                    $classes[] = 'is-available';
                    break;
                case 'approved':
                    $classes[] = 'is-booked';
                    break;
                case 'pending':
                    $classes[] = 'is-pending';
                    break;
                case 'blocked':
                    $classes[] = 'is-blocked';
                    break;
                case 'past':
                    $classes[] = 'is-past';
                    break;
                default:
                    $classes[] = 'is-blocked';
            }

            if ($date === $today) {
                $classes[] = 'is-today';
            }

            // Imported ranges get their own styling so guests can tell a
            // synced Airbnb booking from a block the owner created.
            if ($info['status'] === 'blocked' && !empty($info['source']) && strpos($info['source'], 'ical:') === 0) {
                $classes[] = 'is-synced';
            }

            $is_selectable = ($info['status'] === 'available');

            $question = $info['status'] === 'available'
                ? sprintf(__('Book %s', 'bluebird-booking'), date_i18n('F j, Y', strtotime($date)))
                : sprintf(__('%s unavailable', 'bluebird-booking'), date_i18n('F j, Y', strtotime($date)));

            $cells[] = '<td class="' . esc_attr(implode(' ', $classes)) . '"'
                . ' data-date="' . esc_attr($date) . '"'
                . ($is_selectable ? ' tabindex="0" role="gridcell"' : ' role="gridcell" aria-disabled="true"')
                . ' aria-label="' . esc_attr($question) . '">'
                . '<span class="bbe-day">' . esc_html($day) . '</span>'
                . '</td>';

            if (count($cells) === 7) {
                echo '<tr>' . implode('', $cells) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
                $cells = array();
            }
        }

        if (!empty($cells)) {
            $next_month_ts = strtotime(sprintf('%04d-%02d-01', $year, $month) . ' +1 month');
            $next_month    = intval(gmdate('n', $next_month_ts));
            $next_year     = intval(gmdate('Y', $next_month_ts));
            $num           = 1;

            while (count($cells) < 7) {
                $date    = sprintf('%04d-%02d-%02d', $next_year, $next_month, $num);
                $cells[] = '<td class="bbe-cal-cell is-past is-muted" data-date="' . esc_attr($date) . '" aria-hidden="true">'
                    . '<span class="bbe-day">' . esc_html($num) . '</span></td>';

                $num++;
            }

            echo '<tr>' . implode('', $cells) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        }
        ?>
    </tbody>
</table>
