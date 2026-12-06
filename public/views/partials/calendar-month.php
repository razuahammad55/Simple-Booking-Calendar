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

        // Empty cells for the days before the 1st. No dates from the previous
        // month are shown (design brief, section 3).
        for ($i = 0; $i < $leading_blanks; $i++) {
            $cells[] = '<td class="bbe-cal-cell is-empty"></td>';
        }

        for ($day = 1; $day <= $total_days; $day++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $info = isset($availability[$date])
                ? $availability[$date]
                : array('status' => 'available', 'available' => true, 'past' => false);

            // Past wins over every other status, so a date that is both past
            // and booked reads as past.
            $status = $info['status'];

            if (!empty($info['past']) || $date < $today) {
                $status = 'past';
            }

            $classes = array('bbe-cal-cell');

            switch ($status) {
                case 'past':
                    $classes[] = 'is-past';
                    break;
                case 'approved':
                    $classes[] = 'is-booked';
                    break;
                case 'pending':
                    $classes[] = 'is-pending';
                    break;
                case 'blocked':
                    $classes[] = 'is-blocked';

                    // Imported ranges are labelled separately in the legend.
                    if (!empty($info['source']) && strpos($info['source'], 'ical:') === 0) {
                        $classes[] = 'is-synced';
                    }
                    break;
                case 'unavailable':
                    $classes[] = 'is-unavailable';
                    break;
                case 'available':
                default:
                    $classes[] = 'is-available';
                    break;
            }

            if ($date === $today) {
                $classes[] = 'is-today';
            }

            $is_selectable = ($status === 'available');

            $label = $is_selectable
                ? sprintf(
                    /* translators: %s: date */
                    __('Book %s', 'bluebird-booking'),
                    date_i18n('F j, Y', strtotime($date))
                )
                : sprintf(
                    /* translators: %s: date */
                    __('%s unavailable', 'bluebird-booking'),
                    date_i18n('F j, Y', strtotime($date))
                );

            $cells[] = '<td class="' . esc_attr(implode(' ', $classes)) . '"'
                . ' data-date="' . esc_attr($date) . '"'
                . ($is_selectable ? ' tabindex="0" role="gridcell"' : ' role="gridcell" aria-disabled="true"')
                . ' aria-label="' . esc_attr($label) . '">'
                . '<span class="bbe-day">' . esc_html($day) . '</span>'
                . '</td>';

            if (count($cells) === 7) {
                echo '<tr>' . implode('', $cells) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
                $cells = array();
            }
        }

        // Remaining cells stay empty: never borrow days from the next month.
        if (!empty($cells)) {
            while (count($cells) < 7) {
                $cells[] = '<td class="bbe-cal-cell is-empty"></td>';
            }

            echo '<tr>' . implode('', $cells) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        }
        ?>
    </tbody>
</table>
