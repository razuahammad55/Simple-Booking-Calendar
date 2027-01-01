<?php
/**
 * Email notification integration fixture. ONLY run on a disposable WordPress
 * installation/database. Creates suites and bookings and changes settings.
 * A PHPMailer subclass captures messages; it never sends real email.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    exit("Refusing to run without BBE_TEST_FIXTURE=true on a disposable site.\n");
}
if (!defined('DOING_AJAX')) {
    define('DOING_AJAX', true);
}
if (!defined('ABSPATH')) {
    $root = getenv('WP_ROOT');
    if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        exit("Set WP_ROOT to a disposable WordPress installation.\n");
    }
    $_SERVER['HTTP_HOST'] = 'example.test';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.25';
    require rtrim($root, '/') . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

class BBE_Email_Fixture_Mailer extends PHPMailer\PHPMailer\PHPMailer {
    public $raise_exception = false;
    public $embedding_behavior = 'normal';
    public function addEmbeddedImage($path, $cid, $name = '', $encoding = 'base64', $type = '', $disposition = 'inline') {
        if ($this->embedding_behavior === 'fail' || ($this->embedding_behavior === 'fail-one' && strpos($cid, 'clock-blue') !== false)) {
            return false;
        }
        if ($this->embedding_behavior === 'throw') {
            throw new RuntimeException('Fixture embedding failure');
        }
        if ($this->embedding_behavior === 'throw-error') {
            throw new Error('Fixture embedding error');
        }
        return parent::addEmbeddedImage($path, $cid, $name, $encoding, $type, $disposition);
    }
    public function send() {
        global $bbe_captured_mail;
        if ($this->raise_exception) {
            throw new RuntimeException('Fixture mail failure');
        }
        // Build and validate the actual MIME message without delivering it.
        if (!$this->preSend()) {
            throw new RuntimeException('Could not build fixture MIME message');
        }
        $bbe_captured_mail[] = array(
            'mime' => $this->getSentMIMEMessage(),
            'to' => $this->getToAddresses(),
            'reply_to' => $this->getReplyToAddresses(),
            'subject' => $this->Subject,
            'body' => $this->Body,
            'attachments' => $this->getAttachments(),
            'from' => $this->From,
            'from_name' => $this->FromName,
            'content_type' => $this->ContentType,
            'charset' => $this->CharSet,
        );
        return true;
    }
}
class BBE_Email_Fixture_Die extends RuntimeException {}
add_filter('wp_die_ajax_handler', function () {
    return function ($message = '') { throw new BBE_Email_Fixture_Die((string) $message); };
});
$bbe_captured_mail = array();
global $phpmailer;
$phpmailer = new BBE_Email_Fixture_Mailer(true);
$phpmailer::$validator = function ($email) { return (bool) is_email($email); };
wp_set_current_user(1);
if (!function_exists('bbe')) {
    $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
    if (is_wp_error($activation)) {
        exit('Activation failed: ' . $activation->get_error_message() . "\n");
    }
}
$plugin = bbe();
$plugin->cpt->register_post_type();
$checks = 0;
function bbe_email_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbe_email_ajax($object, $method, $post) {
    $_POST = $post;
    $_REQUEST = $post;
    ob_start();
    try {
        $object->$method();
    } catch (BBE_Email_Fixture_Die $expected) {
        // wp_send_json_* terminates the Ajax request via wp_die().
    }
    $output = ob_get_clean();
    $result = json_decode($output, true);
    if (!is_array($result)) {
        throw new RuntimeException('Invalid Ajax JSON: ' . $output);
    }
    return $result;
}
function bbe_email_submit($suite_id, $start, $end, $name = 'Clara Vance') {
    global $plugin;
    wp_set_current_user(0);
    return bbe_email_ajax($plugin->frontend, 'ajax_submit_booking', array(
        'nonce' => wp_create_nonce('bbe_public_nonce'),
        'suite' => (string) $suite_id,
        'guest_name' => $name,
        'guest_email' => 'clara@example.test',
        'guest_phone' => '(555) 234-8910',
        'guest_count' => 2,
        'check_in' => $start,
        'check_out' => $end,
        'guest_notes' => "Arriving around 4 PM\nAnniversary & roses",
        'bbe_hp' => '',
    ));
}
function bbe_email_status($booking_id, $status, $expected_status = null) {
    global $plugin;
    wp_set_current_user(1);
    $post = array(
        'nonce' => wp_create_nonce('bbe_admin_nonce'),
        'booking_id' => $booking_id,
        'status' => $status,
    );
    if ($expected_status !== null) {
        $post['expected_status'] = $expected_status;
    }
    return bbe_email_ajax($plugin->admin, 'ajax_update_booking_status', $post);
}
function bbe_email_link($html, $label) {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    foreach ($doc->getElementsByTagName('a') as $link) {
        if (strpos($link->textContent, $label) !== false) {
            return $link->getAttribute('href');
        }
    }
    return '';
}
function bbe_email_xpath($html) {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($doc);
}
function bbe_email_check_background($html, $name) {
    $xpath = bbe_email_xpath($html);
    $body = $xpath->query('//body')->item(0);
    $outer = $xpath->query('//body/table')->item(0);
    bbe_email_check($body && strpos($body->getAttribute('style'), 'background-color:#cfccd9') !== false, $name . ' body has the requested background');
    bbe_email_check($outer && strtolower($outer->getAttribute('bgcolor')) === '#cfccd9' && strpos($outer->getAttribute('style'), 'background-color:#cfccd9') !== false, $name . ' outer email table has the same background for mail clients');
    bbe_email_check(stripos($html, '#1d1e22') === false, $name . ' has no old black background');
}
function bbe_email_check_footer($html, $name, $expected = 'Questions? Reply directly to this email') {
    $xpath = bbe_email_xpath($html);
    $footer = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-footer-label ")]')->item(0);
    bbe_email_check($footer && trim($footer->textContent) === $expected, $name . ' uses the expected guest footer');
    $style = $footer ? $footer->getAttribute('style') : '';
    bbe_email_check(strpos($style, 'font-size:16px') !== false && strpos($style, 'font-weight:bold') !== false, $name . ' footer is slightly smaller but still emphasized inline');
}
function bbe_email_check_icons($mail, $expected) {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $mail['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $names = array();
    $attachments = array();
    foreach ($mail['attachments'] as $attachment) {
        if ($attachment[6] === 'inline') {
            $attachments[$attachment[7]] = $attachment;
        }
    }
    bbe_email_check(strpos($mail['mime'], 'multipart/related') !== false, 'message has related inline MIME parts');
    foreach ($doc->getElementsByTagName('img') as $image) {
        $name = $image->getAttribute('data-icon');
        bbe_email_check((bool) preg_match('/^[a-z-]+$/', $name), 'email icon has a fixed, safe name');
        $cid = 'bbe-email-' . $name . '@bluebird-booking';
        bbe_email_check($image->getAttribute('src') === 'cid:' . $cid, 'icon references its inline MIME part');
        $file = BBE_PLUGIN_DIR . 'public/images/email/' . $name . '.png';
        $dimensions = is_file($file) ? getimagesize($file) : false;
        bbe_email_check($dimensions && $dimensions[0] === 96 && $dimensions[1] === 96 && $dimensions[2] === IMAGETYPE_PNG, 'icon is a bundled, high-resolution PNG');
        bbe_email_check(isset($attachments[$cid]) && $attachments[$cid][0] === $file && $attachments[$cid][4] === 'image/png', 'referenced PNG is attached inline');
        bbe_email_check(substr_count($mail['mime'], 'Content-ID: <' . $cid . '>') === 1, 'inline Content-ID appears once in MIME');
        $pattern = '/Content-ID:\\s*<' . preg_quote($cid, '/') . '>\\r?\\nContent-Disposition:\\s*inline;[^\\r\\n]*\\r?\\n\\r?\\n([A-Za-z0-9+\\/\\s=]+?)(?=\\r?\\n--)/';
        $matched = preg_match($pattern, $mail['mime'], $match);
        $decoded = $matched ? base64_decode(preg_replace('/\\s+/', '', $match[1]), true) : false;
        bbe_email_check($decoded !== false && $decoded === file_get_contents($file), 'MIME part contains the exact PNG bytes');
        bbe_email_check($image->hasAttribute('alt') && $image->getAttribute('alt') === '', 'decorative icon has empty alternative text');
        $names[] = $name;
    }
    bbe_email_check(count($attachments) === count(array_unique($names)), 'each used icon is embedded once, with no unrelated attachments');
    foreach ($expected as $name) {
        bbe_email_check(in_array($name, $names, true), 'message includes ' . $name . ' icon');
    }
}
function bbe_email_fixture($name, $html) {
    $dir = ABSPATH . '.bbe-email-fixtures';
    if (!is_dir($dir) && !wp_mkdir_p($dir)) {
        throw new RuntimeException('Could not create disposable fixture directory.');
    }
    if (file_put_contents($dir . '/' . $name . '.html', $html) === false) {
        throw new RuntimeException('Could not write disposable email fixture.');
    }
}

try {
    // Make the fallback address explicit instead of depending on the site's
    // installation-time administrator email. WordPress may notify the old
    // address about this setup change; it is not a booking notification.
    update_option('admin_email', 'admin@example.test');
    $bbe_captured_mail = array();
    $settings = (array) get_option('bbe_settings', array());
    $settings['admin_email'] = 'owner@example.test';
    $settings['business_name'] = 'Bluebird & Estate';
    $settings['brand_accent'] = '#2c3b91';
    $settings['currency_symbol'] = '$';
    $settings['date_format'] = 'M j, Y';
    $settings['email_sender_name'] = 'Bluebird Reservations';
    $settings['email_sender_address'] = 'noreply@example.test';
    $settings['enable_admin_notifications'] = 1;
    $settings['enable_guest_notifications'] = 1;
    $settings['enable_status_notifications'] = 1;
    $settings['subject_admin_new'] = 'Admin {reference} | {suite} | {business}';
    $settings['subject_guest_confirmation'] = 'Received {reference} | {suite} | {business}';
    $settings['subject_guest_approved'] = 'Approved {reference} | {suite} | {business}';
    $settings['subject_guest_rejected'] = 'Declined {reference} | {suite} | {business}';
    $settings['subject_guest_cancelled'] = 'Cancelled {reference} | {suite} | {business}';
    // Simulate an existing installation created before these settings existed.
    unset($settings['check_in_time'], $settings['check_out_time']);
    update_option('bbe_settings', $settings);
    $defaults = $plugin->settings->get_all();
    bbe_email_check($defaults['check_in_time'] === '15:00' && $defaults['check_out_time'] === '11:00', 'existing installations receive the mockup default times');
    ob_start();
    $plugin->settings->render_settings_page();
    $settings_html = ob_get_clean();
    $settings_page = bbe_email_xpath($settings_html);
    bbe_email_check($settings_page->query('//input[@type="time" and @name="check_in_time" and @value="15:00"]')->length === 1 && $settings_page->query('//input[@type="time" and @name="check_out_time" and @value="11:00"]')->length === 1, 'settings screen exposes editable check-in and check-out times');
    bbe_email_fixture('settings', $settings_html);

    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Sky & Blue Suite'), true);
    bbe_email_check(!is_wp_error($post_id) && $post_id > 0, 'create suite');
    update_post_meta($post_id, BBE_CPT::META_RATE, '300.50');
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $property_id = $plugin->properties->save_from_post($post_id, 'Sky & Blue Suite');
    $plugin->properties->update($property_id, array('max_guests' => 5, 'min_nights' => 2));
    $property = $plugin->properties->get($property_id);
    bbe_email_check($property && $property->post_id == $post_id, 'suite has a bookable property');

    // This disposable fixture may be rerun before its own rate limit expires.
    delete_transient('bbe_rate_' . md5('192.0.2.25'));
    $today = current_time('Y-m-d');
    $start = gmdate('Y-m-d', strtotime($today . ' +30 days'));
    $end = gmdate('Y-m-d', strtotime($today . ' +33 days'));
    $response = bbe_email_submit($property_id, $start, $end);
    bbe_email_check(!empty($response['success']) && !empty($response['data']['booking']['id']), 'guest Ajax form creates a booking');
    $id = (int) $response['data']['booking']['id'];
    $booking = $plugin->db->get_booking($id);
    $reference = $booking->booking_reference;
    bbe_email_check($booking->status === 'pending', 'new booking is pending');
    bbe_email_check(count($bbe_captured_mail) === 2, 'new request sends admin and guest emails');
    list($admin, $pending) = $bbe_captured_mail;
    bbe_email_check($admin['to'][0][0] === 'owner@example.test' && $pending['to'][0][0] === 'clara@example.test', 'each email reaches the configured recipient');
    bbe_email_check($admin['subject'] === 'Admin ' . $reference . ' | Sky & Blue Suite | Bluebird & Estate', 'custom admin subject substitutes variables');
    bbe_email_check($pending['subject'] === 'Received ' . $reference . ' | Sky & Blue Suite | Bluebird & Estate', 'custom guest subject substitutes variables');
    foreach (array($admin, $pending) as $mail) {
        bbe_email_check($mail['from'] === 'noreply@example.test' && $mail['from_name'] === 'Bluebird Reservations', 'configured sender preserved');
        bbe_email_check($mail['content_type'] === 'text/html' && strtoupper($mail['charset']) === 'UTF-8', 'actual PHPMailer receives HTML and UTF-8');
        bbe_email_check((bool) preg_match('/Content-Type:\\s*text\\/html;\\s*charset=UTF-8/i', $mail['mime']), 'PHPMailer builds an HTML UTF-8 MIME message');
        bbe_email_check(strpos($mail['body'], $reference) !== false && strpos($mail['body'], 'Sky &amp; Blue Suite') !== false, 'real reference and escaped suite name appear');
        bbe_email_check(strpos($mail['body'], date_i18n('M j, Y', strtotime($start))) !== false && strpos($mail['body'], date_i18n('M j, Y', strtotime($end))) !== false, 'real dates use configured format');
        bbe_email_check(strpos($mail['body'], '@media screen and (max-width: 520px)') !== false && strpos($mail['body'], 'role="presentation"') !== false, 'responsive, table-based HTML shell');
        bbe_email_check(strpos($mail['body'], 'max-width:800px') !== false && strpos($mail['body'], 'width="800"') !== false, 'desktop and Outlook shells both allow 800px');
        bbe_email_check(strpos($mail['body'], 'background-color:#102276') !== false, 'default header matches the navy mockup');
    }
    bbe_email_check_background($admin['body'], 'admin request');
    bbe_email_check_background($pending['body'], 'guest pending');
    bbe_email_check_footer($pending['body'], 'guest pending');
    bbe_email_check(strpos($admin['body'], 'Questions? Reply directly to this email') === false, 'admin footer is not replaced by the guest footer');
    bbe_email_check_icons($admin, array('bell-white', 'person-blue', 'people-blue', 'mail-blue', 'phone-blue', 'note-blue', 'arrow-white'));
    bbe_email_check_icons($pending, array('house-white', 'clock-blue', 'shield-blue'));
    bbe_email_check(empty($admin['reply_to']) && isset($pending['reply_to']['owner@example.test']), 'guest Reply-To targets owner while admin headers remain unchanged');
    bbe_email_check(strpos($admin['body'], 'Clara Vance') !== false && strpos($admin['body'], 'clara@example.test') !== false && strpos($admin['body'], '(555) 234-8910') !== false, 'admin receives guest contact details');
    bbe_email_check(strpos($admin['body'], 'Special Requests/Questions:') !== false && strpos($admin['body'], 'Arrival notes:') === false && strpos($admin['body'], 'Anniversary &amp; roses') !== false && strpos($admin['body'], '<br') !== false, 'admin receives escaped multiline special requests under the new label');
    bbe_email_check(strpos($admin['body'], 'contact the guest directly to arrange payment, then approve or decline the request in WordPress.') !== false, 'admin instructions keep payment arrangements before approval');
    bbe_email_check(strpos($admin['body'], 'Action Required') !== false && strpos($admin['body'], 'Estimated total') !== false && strpos($admin['body'], '$901.50') !== false, 'admin request shows status and current-rate estimate');
    bbe_email_check(strpos($pending['body'], 'Pending Owner Approval') !== false && strpos($pending['body'], 'Thank you, Clara') !== false, 'guest request has pending badge and greeting');
    bbe_email_check(strpos($pending['body'], '2-night min') !== false && strpos($pending['body'], '$300.50') !== false && strpos($pending['body'], '$901.50') !== false && strpos($pending['body'], 'Current estimate') !== false, 'guest request shows actual minimum, rate and estimated total');
    bbe_email_check(strpos($pending['body'], 'No payment is collected through the booking form') !== false && strpos($pending['body'], 'Paid in full') === false, 'pending request does not claim a payment was collected');
    $pending_xpath = bbe_email_xpath($pending['body']);
    $steps = $pending_xpath->query('//table[contains(concat(" ", normalize-space(@class), " "), " bbe-steps-card ")]//strong');
    $expected_steps = array(
        'Owner reaches out: Within 24 hours, the owner will contact you by email or phone to confirm availability and will approve or decline the booking.',
        'Pay via CashApp or Venmo: Complete payment directly with the owner using the instructions they share within 24 hours to complete the booking.',
        'Dates secured: Once payment is received, the owner will confirm receipt of payment and your booking will be complete.',
    );
    bbe_email_check($steps->length === count($expected_steps), 'request has three manual-payment steps');
    foreach ($expected_steps as $index => $step) {
        $actual = $steps->item($index) ? preg_replace('/\s+/u', ' ', trim($steps->item($index)->parentNode->textContent)) : '';
        bbe_email_check($actual === $step, 'request has the specified payment step ' . ($index + 1));
    }
    $pending_in = $pending_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-check-in-time ")]');
    $pending_out = $pending_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-check-out-time ")]');
    bbe_email_check($pending_in->length === 1 && trim($pending_in->item(0)->textContent) === 'From 3:00 PM' && strpos($pending_in->item(0)->parentNode->textContent, date_i18n('M j, Y', strtotime($start))) !== false, 'request shows check-in time below its date');
    bbe_email_check($pending_out->length === 1 && trim($pending_out->item(0)->textContent) === 'By 11:00 AM' && strpos($pending_out->item(0)->parentNode->textContent, date_i18n('M j, Y', strtotime($end))) !== false, 'request shows check-out time below its date');
    bbe_email_check(strpos($pending['body'], 'Anniversary &amp; roses') === false && strpos($pending['body'], '(555) 234-8910') === false, 'guest notes and phone are not copied into the guest email');
    $review = bbe_email_link($admin['body'], 'Review in WordPress');
    parse_str((string) wp_parse_url($review, PHP_URL_QUERY), $review_query);
    bbe_email_check(!empty($review_query['page']) && $review_query['page'] === 'bbe-bookings' && !empty($review_query['s']) && $review_query['s'] === $reference, 'review button opens filtered bookings list');
    $found = $plugin->db->get_bookings(array('search' => $review_query['s']));
    bbe_email_check(count($found['bookings']) >= 1 && (int) $found['bookings'][0]->id === $id, 'review search actually finds requested booking');
    wp_set_current_user(1);
    $_GET = $review_query;
    ob_start();
    $plugin->admin->render_bookings_page();
    $review_page = ob_get_clean();
    bbe_email_check(strpos($review_page, 'data-id="' . $id . '"') !== false && strpos($review_page, $reference) !== false && strpos($review_page, 'bbe-btn-view') !== false && strpos($review_page, 'bbe-btn-approve') === false, 'review link renders the booking and its View action');
    bbe_email_check(strpos(bbe_email_link($admin['body'], 'Email Clara'), 'mailto:clara@example.test?subject=') === 0, 'personalized email button opens the guest address');
    bbe_email_fixture('admin', $admin['body']);
    bbe_email_fixture('pending', $pending['body']);

    wp_set_current_user(0);
    $before = count($bbe_captured_mail);
    $denied = bbe_email_ajax($plugin->admin, 'ajax_update_booking_status', array(
        'nonce' => wp_create_nonce('bbe_admin_nonce'), 'booking_id' => $id, 'status' => 'approved',
    ));
    bbe_email_check(empty($denied['success']) && $plugin->db->get_booking($id)->status === 'pending' && count($bbe_captured_mail) === $before, 'unauthorized status change cannot trigger a guest email');

    // The owner approves after collecting payment outside the plugin.
    $before = count($bbe_captured_mail);
    $stale_status = bbe_email_status($id, 'approved', 'rejected');
    bbe_email_check(empty($stale_status['success']) && $plugin->db->get_booking($id)->status === 'pending' && count($bbe_captured_mail) === $before, 'a stale modal cannot change status or send email');
    $approved_result = bbe_email_status($id, 'approved', 'pending');
    bbe_email_check(!empty($approved_result['success']) && count($bbe_captured_mail) === $before + 1, 'modal Ajax approval sends one guest email');
    $approved = end($bbe_captured_mail);
    bbe_email_check($approved['to'][0][0] === 'clara@example.test' && $approved['subject'] === 'Approved ' . $reference . ' | Sky & Blue Suite | Bluebird & Estate', 'approval recipient and subject');
    bbe_email_check(isset($approved['reply_to']['owner@example.test']) && strpos($approved['body'], 'Booking Approved') !== false && strpos($approved['body'], 'Your stay is confirmed, Clara') !== false, 'approval badge, greeting and reply address');
    bbe_email_check(strpos($approved['body'], '#ddf8e3') !== false && strpos($approved['body'], date_i18n('M j, Y', strtotime($start))) !== false, 'approval has green styling and actual dates');
    bbe_email_check_background($approved['body'], 'approved');
    bbe_email_check_footer($approved['body'], 'approved');
    bbe_email_check_icons($approved, array('house-white', 'check-green'));
    $approved_xpath = bbe_email_xpath($approved['body']);
    $approved_rate = $approved_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-approved-rate ")]');
    $approved_badge = $approved_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-paid-badge ")]');
    $approved_total = $approved_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-approved-total ")]');
    bbe_email_check($approved_rate->length === 1 && trim($approved_rate->item(0)->textContent) === '$300.50 × 3 nights', 'approval shows the suite rate and booked nights');
    bbe_email_check($approved_badge->length === 1 && trim($approved_badge->item(0)->textContent) === 'Paid in full', 'approval shows the paid-in-full badge');
    bbe_email_check($approved_total->length === 1 && trim($approved_total->item(0)->textContent) === '$901.50', 'approval shows the calculated total');
    bbe_email_check(strpos($approved_total->item(0)->parentNode->getAttribute('style'), 'color:#237748') !== false, 'approval total retains the green mockup styling');
    $approved_strip = $approved_xpath->query('//table[contains(concat(" ", normalize-space(@class), " "), " bbe-status-strip-approved ")]')->item(0);
    bbe_email_check($approved_strip && strpos($approved_strip->textContent, 'Confirmed') === false && strpos($approved_strip->textContent, 'Approved') === false, 'approval replaces the old strip without changing the heading');
    $in_time = $approved_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-check-in-time ")]');
    $out_time = $approved_xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bbe-check-out-time ")]');
    bbe_email_check($in_time->length === 1 && trim($in_time->item(0)->textContent) === 'From 3:00 PM' && strpos($in_time->item(0)->parentNode->textContent, date_i18n('M j, Y', strtotime($start))) !== false, 'check-in instruction appears below the check-in date');
    bbe_email_check($out_time->length === 1 && trim($out_time->item(0)->textContent) === 'By 11:00 AM' && strpos($out_time->item(0)->parentNode->textContent, date_i18n('M j, Y', strtotime($end))) !== false, 'check-out instruction appears below the check-out date');

    // Match the mockup exactly at $300/night, then verify a later rate change.
    update_post_meta($post_id, BBE_CPT::META_RATE, '300');
    $plugin->notifications->send_status_notification($id, 'approved');
    $mockup_approved = end($bbe_captured_mail);
    bbe_email_check(strpos($mockup_approved['body'], '$300 × 3 nights') !== false && strpos($mockup_approved['body'], 'Paid in full') !== false && strpos($mockup_approved['body'], '$900.00') !== false, 'approval matches the mockup example');
    bbe_email_fixture('approved', $mockup_approved['body']);
    update_post_meta($post_id, BBE_CPT::META_RATE, '9999');
    $plugin->notifications->send_status_notification($id, 'approved');
    $changed_rate = end($bbe_captured_mail);
    bbe_email_check(strpos($changed_rate['body'], '$9,999 × 3 nights') !== false && strpos($changed_rate['body'], '$29,997.00') !== false && strpos($changed_rate['body'], '$901.50') === false, 'approval calculates from the current rate, not a stored historical price');
    bbe_email_fixture('approved-large', $changed_rate['body']);

    // Editable site-wide times must be respected, validated and optional.
    $time_settings = $plugin->settings->get_all();
    $time_settings['check_in_time'] = '16:30';
    $time_settings['check_out_time'] = '10:15';
    $settings_form = $time_settings;
    $settings_form['bbe_save_settings'] = '1';
    $settings_form['bbe_settings_nonce'] = 'invalid';
    $_POST = $settings_form;
    ob_start();
    $plugin->settings->render_settings_page();
    ob_end_clean();
    $saved_times = $plugin->settings->get_all();
    bbe_email_check($saved_times['check_in_time'] === '15:00' && $saved_times['check_out_time'] === '11:00', 'an invalid settings nonce cannot change arrival times');
    $settings_form['bbe_settings_nonce'] = wp_create_nonce('bbe_save_settings');
    $_POST = $settings_form;
    ob_start();
    $plugin->settings->render_settings_page();
    $saved_page = bbe_email_xpath(ob_get_clean());
    $_POST = array();
    $saved_times = $plugin->settings->get_all();
    bbe_email_check($saved_times['check_in_time'] === '16:30' && $saved_times['check_out_time'] === '10:15' && $saved_page->query('//input[@name="check_in_time" and @value="16:30"]')->length === 1 && $saved_page->query('//input[@name="check_out_time" and @value="10:15"]')->length === 1, 'settings form saves and displays custom local times');
    $plugin->notifications->send_status_notification($id, 'approved');
    $custom_times = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($custom_times, 'From 4:30 PM') !== false && strpos($custom_times, 'By 10:15 AM') !== false && strpos($custom_times, 'From 3:00 PM') === false, 'approval uses the configured times instead of the defaults');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $custom_pending = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($custom_pending, 'From 4:30 PM') !== false && strpos($custom_pending, 'By 10:15 AM') !== false && strpos($custom_pending, 'From 3:00 PM') === false, 'guest request uses the same configured times');
    $partial_times = $time_settings;
    unset($partial_times['check_in_time'], $partial_times['check_out_time']);
    $saved_times = $plugin->settings->save_settings($partial_times);
    bbe_email_check($saved_times['check_in_time'] === '16:30' && $saved_times['check_out_time'] === '10:15', 'older or partial settings submissions preserve custom times');
    $invalid_times = $time_settings;
    $invalid_times['check_in_time'] = '24:01';
    $invalid_times['check_out_time'] = array('11:00');
    $saved_times = $plugin->settings->save_settings($invalid_times);
    bbe_email_check($saved_times['check_in_time'] === '16:30' && $saved_times['check_out_time'] === '10:15', 'invalid or non-scalar times cannot replace valid settings');
    $time_settings['check_in_time'] = '';
    $time_settings['check_out_time'] = '10:15';
    $plugin->settings->save_settings($time_settings);
    $plugin->notifications->send_status_notification($id, 'approved');
    $one_time = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($one_time, 'class="bbe-check-in-time"') === false && strpos($one_time, 'By 10:15 AM') !== false, 'check-in time can be omitted without hiding check-out');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $one_pending_time = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($one_pending_time, 'class="bbe-check-in-time"') === false && strpos($one_pending_time, 'By 10:15 AM') !== false, 'pending request can omit check-in time independently');
    $time_settings['check_in_time'] = '16:30';
    $time_settings['check_out_time'] = '';
    $plugin->settings->save_settings($time_settings);
    $plugin->notifications->send_status_notification($id, 'approved');
    $one_time = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($one_time, 'From 4:30 PM') !== false && strpos($one_time, 'class="bbe-check-out-time"') === false, 'check-out time can be omitted without hiding check-in');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $one_pending_time = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($one_pending_time, 'From 4:30 PM') !== false && strpos($one_pending_time, 'class="bbe-check-out-time"') === false, 'pending request can omit check-out time independently');
    $time_settings['check_in_time'] = '';
    $saved_times = $plugin->settings->save_settings($time_settings);
    $plugin->notifications->send_status_notification($id, 'approved');
    $no_times = end($bbe_captured_mail)['body'];
    bbe_email_check($saved_times['check_in_time'] === '' && $saved_times['check_out_time'] === '' && strpos($no_times, 'class="bbe-check-in-time"') === false && strpos($no_times, 'class="bbe-check-out-time"') === false, 'blank times omit the corresponding instructions');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $pending_no_times = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($pending_no_times, 'class="bbe-check-in-time"') === false && strpos($pending_no_times, 'class="bbe-check-out-time"') === false, 'blank times also omit both instructions from the guest request');
    $time_settings['check_in_time'] = '00:00';
    $time_settings['check_out_time'] = '23:59';
    $plugin->settings->save_settings($time_settings);
    $previous_timezone = get_option('timezone_string');
    update_option('timezone_string', 'Pacific/Auckland');
    $plugin->notifications->send_status_notification($id, 'approved');
    $edge_times = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($edge_times, 'From 12:00 AM') !== false && strpos($edge_times, 'By 11:59 PM') !== false, 'local wall times are not shifted by the site timezone');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $pending_edge_times = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($pending_edge_times, 'From 12:00 AM') !== false && strpos($pending_edge_times, 'By 11:59 PM') !== false, 'pending request also preserves local wall times');
    update_option('timezone_string', $previous_timezone);
    $corrupt_times = $time_settings;
    $corrupt_times['check_in_time'] = '<script>bad</script>';
    $corrupt_times['check_out_time'] = '25:99';
    update_option('bbe_settings', $corrupt_times);
    $plugin->notifications->send_status_notification($id, 'approved');
    $corrupt_mail = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($corrupt_mail, 'class="bbe-check-in-time"') === false && strpos($corrupt_mail, 'class="bbe-check-out-time"') === false && strpos($corrupt_mail, '<script>') === false, 'malformed stored values are never rendered');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $pending_corrupt_mail = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($pending_corrupt_mail, 'class="bbe-check-in-time"') === false && strpos($pending_corrupt_mail, 'class="bbe-check-out-time"') === false && strpos($pending_corrupt_mail, '<script>') === false, 'pending request also omits malformed stored times');
    update_option('bbe_settings', $settings);

    $second_start = gmdate('Y-m-d', strtotime($today . ' +40 days'));
    $second_end = gmdate('Y-m-d', strtotime($today . ' +43 days'));
    $response2 = bbe_email_submit($property_id, $second_start, $second_end, 'Jordan Reed');
    bbe_email_check(!empty($response2['success']), 'second guest submits another request');
    $id2 = (int) $response2['data']['booking']['id'];
    $reference2 = $response2['data']['booking']['booking_reference'];
    $before = count($bbe_captured_mail);
    $declined_result = bbe_email_status($id2, 'rejected', 'pending');
    bbe_email_check(!empty($declined_result['success']) && count($bbe_captured_mail) === $before + 1, 'admin Ajax decline sends one guest email');
    $declined = end($bbe_captured_mail);
    bbe_email_check($declined['subject'] === 'Declined ' . $reference2 . ' | Sky & Blue Suite | Bluebird & Estate' && isset($declined['reply_to']['owner@example.test']), 'decline subject and reply address');
    bbe_email_check(strpos($declined['body'], 'Booking Declined') !== false && strpos($declined['body'], '#fceceb') !== false && strpos($declined['body'], 'Requested check-in') !== false, 'decline has red badge and requested dates');
    bbe_email_check_background($declined['body'], 'declined');
    bbe_email_check_footer($declined['body'], 'declined');
    bbe_email_check_icons($declined, array('house-white', 'x-red', 'calendar-blue', 'arrow-white'));
    bbe_email_check(bbe_email_link($declined['body'], 'Browse Available Suites') === get_post_type_archive_link(BBE_POST_TYPE), 'decline button goes to the real suite archive');
    bbe_email_check(strpos($declined['body'], '$0.00 charged') === false && strpos($declined['body'], 'Paid in full') === false && strpos($declined['body'], 'No payment was collected through the booking form.') !== false && strpos($declined['body'], '$9,999') === false, 'decline does not display the approval-only paid badge or a rate');
    bbe_email_check(strpos($declined['body'], 'class="bbe-check-in-time"') === false && strpos($declined['body'], 'class="bbe-check-out-time"') === false, 'declined requests do not show confirmed arrival instructions');
    bbe_email_fixture('declined', $declined['body']);

    $before = count($bbe_captured_mail);
    $cancelled_result = bbe_email_status($id, 'cancelled', 'approved');
    bbe_email_check(!empty($cancelled_result['success']) && count($bbe_captured_mail) === $before + 1, 'cancellation notification is preserved');
    $cancelled = end($bbe_captured_mail);
    bbe_email_check($cancelled['subject'] === 'Cancelled ' . $reference . ' | Sky & Blue Suite | Bluebird & Estate' && strpos($cancelled['body'], 'Reservation Cancelled') !== false, 'cancelled subject and message remain distinct');
    bbe_email_check(isset($cancelled['reply_to']['owner@example.test']), 'cancelled email can be replied to');
    bbe_email_check_background($cancelled['body'], 'cancelled');
    bbe_email_check_footer($cancelled['body'], 'cancelled');
    bbe_email_check(strpos($cancelled['body'], 'class="bbe-check-in-time"') === false && strpos($cancelled['body'], 'class="bbe-check-out-time"') === false, 'cancelled reservations do not show arrival instructions');
    bbe_email_check(strpos($cancelled['body'], 'Paid in full') === false && strpos($cancelled['body'], '$9,999') === false, 'cancellation does not display the approval-only paid badge or a rate');
    bbe_email_check_icons($cancelled, array('house-white', 'x-red'));
    bbe_email_fixture('cancelled', $cancelled['body']);
    $before = count($bbe_captured_mail);
    bbe_email_check(empty(bbe_email_status($id, 'cancelled')['success']) && count($bbe_captured_mail) === $before, 'unchanged status does not send a duplicate');
    bbe_email_check($plugin->notifications->send_status_notification(999999999, 'approved') === false && $plugin->notifications->send_status_notification($id, 'unknown') === false, 'missing booking and unsupported status are not mailed');

    $settings['enable_status_notifications'] = 0;
    update_option('bbe_settings', $settings);
    $before = count($bbe_captured_mail);
    bbe_email_check(!empty(bbe_email_status($id2, 'approved')['success']) && count($bbe_captured_mail) === $before, 'status toggle suppresses notification');
    $settings['enable_status_notifications'] = 1;
    $settings['enable_admin_notifications'] = 0;
    $settings['enable_guest_notifications'] = 0;
    update_option('bbe_settings', $settings);
    $third_start = gmdate('Y-m-d', strtotime($today . ' +50 days'));
    $third_end = gmdate('Y-m-d', strtotime($today . ' +53 days'));
    $before = count($bbe_captured_mail);
    $response3 = bbe_email_submit($property_id, $third_start, $third_end);
    bbe_email_check(!empty($response3['success']) && count($bbe_captured_mail) === $before, 'request toggles suppress both emails but preserve booking');
    $id3 = (int) $response3['data']['booking']['id'];
    $before = count($bbe_captured_mail);
    bbe_email_check(!empty(bbe_email_status($id3, 'approved')['success']) && count($bbe_captured_mail) === $before + 1, 'status toggle is independent of request toggles');
    $settings['enable_admin_notifications'] = 1;
    $settings['enable_guest_notifications'] = 0;
    update_option('bbe_settings', $settings);
    $before = count($bbe_captured_mail);
    $response4 = bbe_email_submit($property_id, gmdate('Y-m-d', strtotime($today . ' +60 days')), gmdate('Y-m-d', strtotime($today . ' +63 days')));
    bbe_email_check(!empty($response4['success']) && count($bbe_captured_mail) === $before + 1 && end($bbe_captured_mail)['to'][0][0] === 'owner@example.test', 'admin-only request toggle');
    $settings['enable_admin_notifications'] = 0;
    $settings['enable_guest_notifications'] = 1;
    update_option('bbe_settings', $settings);
    $before = count($bbe_captured_mail);
    $response5 = bbe_email_submit($property_id, gmdate('Y-m-d', strtotime($today . ' +70 days')), gmdate('Y-m-d', strtotime($today . ' +73 days')));
    bbe_email_check(!empty($response5['success']) && count($bbe_captured_mail) === $before + 1 && end($bbe_captured_mail)['to'][0][0] === 'clara@example.test', 'guest-only request toggle');

    delete_post_meta($post_id, BBE_CPT::META_RATE);
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $missing_rate = end($bbe_captured_mail);
    bbe_email_check(strpos($missing_rate['body'], 'The total will be confirmed directly') !== false && strpos($missing_rate['body'], '$0.00') === false, 'missing rate is not presented as zero');
    $plugin->notifications->send_status_notification($id, 'approved');
    $unpriced_approval = end($bbe_captured_mail);
    bbe_email_check(strpos($unpriced_approval['body'], 'Paid in full') !== false && strpos($unpriced_approval['body'], 'bbe-approved-rate') === false && strpos($unpriced_approval['body'], 'bbe-approved-total') === false && strpos($unpriced_approval['body'], '$0.00') === false, 'approval without a rate omits prices instead of inventing a zero total');
    bbe_email_fixture('approved-unpriced', $unpriced_approval['body']);
    update_post_meta($post_id, BBE_CPT::META_RATE, '-12');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    bbe_email_check(strpos(end($bbe_captured_mail)['body'], 'Current estimate') === false, 'negative rate is not used');
    update_post_meta($post_id, BBE_CPT::META_RATE, '0');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $zero_guest = end($bbe_captured_mail);
    bbe_email_check(strpos($zero_guest['body'], '$0.00') === false && strpos($zero_guest['body'], 'The total will be confirmed directly') !== false, 'zero rate is not presented as a free stay');
    $plugin->notifications->send_status_notification($id, 'approved');
    bbe_email_check(strpos(end($bbe_captured_mail)['body'], 'bbe-approved-total') === false && strpos(end($bbe_captured_mail)['body'], '$0.00') === false, 'zero rate is also omitted from approval');
    $plugin->notifications->send_admin_notification($booking, $property);
    bbe_email_check(strpos(end($bbe_captured_mail)['body'], '$0.00') === false && strpos(end($bbe_captured_mail)['body'], 'Estimated total') === false, 'zero rate is also unpriced for admin');
    update_post_meta($post_id, BBE_CPT::META_RATE, '0.001');
    $plugin->notifications->send_guest_confirmation($booking, $property);
    bbe_email_check(strpos(end($bbe_captured_mail)['body'], '$0.00') === false, 'rate rounding to zero is not presented as a free stay');
    update_post_meta($post_id, BBE_CPT::META_RATE, '250');
    $settings['currency_symbol'] = '€';
    $settings['brand_accent'] = '#762b96';
    update_option('bbe_settings', $settings);
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $custom = end($bbe_captured_mail);
    bbe_email_check(strpos($custom['body'], '€750.00') !== false && strpos($custom['body'], '#57206e') !== false, 'currency and custom brand accent affect email');
    $plugin->notifications->send_status_notification($id, 'approved');
    $custom_approval = end($bbe_captured_mail);
    bbe_email_check(strpos($custom_approval['body'], '€250 × 3 nights') !== false && strpos($custom_approval['body'], '€750.00') !== false && strpos($custom_approval['body'], 'Paid in full') !== false, 'approval respects the configured currency and rate');
    $plugin->properties->update($property_id, array('min_nights' => 1));
    delete_transient('bbe_rate_' . md5('192.0.2.25'));
    $one_night = bbe_email_submit($property_id, gmdate('Y-m-d', strtotime($today . ' +80 days')), gmdate('Y-m-d', strtotime($today . ' +81 days')));
    bbe_email_check(!empty($one_night['success']), 'guest can request a one-night stay when permitted');
    $one_night_id = (int) $one_night['data']['booking']['id'];
    bbe_email_check(!empty(bbe_email_status($one_night_id, 'approved')['success']), 'owner can approve the one-night stay');
    $one_night_approval = end($bbe_captured_mail);
    bbe_email_check(strpos($one_night_approval['body'], '€250 × 1 night') !== false && strpos($one_night_approval['body'], '€250.00') !== false, 'approval calculates a different stay length and uses the singular night label');
    $plugin->notifications->send_guest_confirmation($booking, null);
    bbe_email_check(strpos(end($bbe_captured_mail)['body'], 'The total will be confirmed directly') !== false, 'missing suite has a safe, unpriced fallback');

    $evil_booking = clone $booking;
    $evil_booking->guest_name = '<img src=x onerror=alert(1)>';
    $evil_booking->guest_notes = "<script>alert('x')</script> & hello";
    $evil_property = clone $property;
    $evil_property->name = '<svg onload=alert(1)>';
    $plugin->notifications->send_admin_notification($evil_booking, $evil_property);
    $escaped = end($bbe_captured_mail)['body'];
    bbe_email_check(strpos($escaped, '<script>') === false && strpos($escaped, '<img src=x') === false && strpos($escaped, '<svg') === false && strpos($escaped, '&lt;img') !== false && strpos($escaped, '&lt;svg') !== false, 'guest and suite markup is escaped');
    $long = clone $booking;
    $long->guest_name = str_repeat('W', 90);
    $long->guest_email = str_repeat('long', 12) . '@example.test';
    $long->guest_notes = str_repeat('N', 200);
    $plugin->notifications->send_admin_notification($long, $property);
    bbe_email_fixture('long-admin', end($bbe_captured_mail)['body']);

    $settings['admin_email'] = 'invalid-address';
    update_option('bbe_settings', $settings);
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $fallback_reply = end($bbe_captured_mail);
    bbe_email_check(isset($fallback_reply['reply_to']['admin@example.test']), 'invalid configured owner address falls back to WordPress admin');
    bbe_email_check_footer($fallback_reply['body'], 'fallback reply address');
    // WordPress sanitizes admin_email on update, so override it only within
    // this fixture to exercise a broken/missing fallback configuration.
    $invalid_admin = function () { return 'not-an-email'; };
    add_filter('pre_option_admin_email', $invalid_admin);
    $plugin->notifications->send_guest_confirmation($booking, $property);
    $no_reply = end($bbe_captured_mail);
    bbe_email_check(empty($no_reply['reply_to']) && strpos($no_reply['body'], 'Reply directly to this email') === false, 'request does not invite a reply with no valid address');
    bbe_email_check_footer($no_reply['body'], 'no-reply request', 'Questions? Visit our website.');
    foreach (array('approved', 'rejected', 'cancelled') as $no_reply_status) {
        $plugin->notifications->send_status_notification($id2, $no_reply_status);
        $no_reply_mail = end($bbe_captured_mail);
        bbe_email_check(empty($no_reply_mail['reply_to']) && strpos($no_reply_mail['body'], 'Reply directly to this email') === false, $no_reply_status . ' does not invite a reply with no valid address');
        bbe_email_check_footer($no_reply_mail['body'], 'no-reply ' . $no_reply_status, 'Questions? Visit our website.');
        if ($no_reply_status === 'rejected') {
            bbe_email_check(strpos($no_reply_mail['body'], 'contact us for tailored suggestions') !== false && strpos($no_reply_mail['body'], 'reply to this email for tailored suggestions') === false, 'decline alternatives do not invite replies when no valid reply address exists');
        }
    }
    remove_filter('pre_option_admin_email', $invalid_admin);
    $settings['admin_email'] = 'owner@example.test';
    update_option('bbe_settings', $settings);

    foreach (array('fail', 'throw', 'throw-error') as $behavior) {
        $phpmailer->embedding_behavior = $behavior;
        bbe_email_check($plugin->notifications->send_guest_confirmation($booking, $property), 'email still sends if embedding ' . $behavior . ' occurs');
        $fallback_mail = end($bbe_captured_mail);
        bbe_email_check(strpos($fallback_mail['body'], 'public/images/email/house-white.png?ver=' . BBE_VERSION) !== false && strpos($fallback_mail['body'], 'src="cid:') === false && empty($fallback_mail['attachments']), 'embedding failure retains hosted image URLs without broken CIDs');
    }
    $phpmailer->embedding_behavior = 'fail-one';
    bbe_email_check($plugin->notifications->send_guest_confirmation($booking, $property), 'a single unavailable icon does not prevent delivery');
    $partial_mail = end($bbe_captured_mail);
    bbe_email_check(strpos($partial_mail['body'], 'public/images/email/clock-blue.png?ver=' . BBE_VERSION) !== false && strpos($partial_mail['body'], 'src="cid:bbe-email-house-white@bluebird-booking"') !== false && count($partial_mail['attachments']) === 2, 'only the unavailable icon falls back to a hosted URL');
    $phpmailer->embedding_behavior = 'normal';
    $intercepted = null;
    $short_circuit = function ($pre, $args) use (&$intercepted) { $intercepted = $args; return true; };
    add_filter('pre_wp_mail', $short_circuit, 10, 2);
    bbe_email_check($plugin->notifications->send_guest_confirmation($booking, $property), 'a mail integration may short-circuit wp_mail');
    remove_filter('pre_wp_mail', $short_circuit, 10);
    bbe_email_check(is_array($intercepted) && strpos($intercepted['message'], 'public/images/email/house-white.png?ver=' . BBE_VERSION) !== false && strpos($intercepted['message'], 'src="cid:') === false, 'mail integrations bypassing PHPMailer receive hosted image URLs');

    bbe_email_check(!has_action('phpmailer_init', array($plugin->notifications, 'config_sender')) && !has_filter('wp_mail_content_type', array($plugin->notifications, 'set_html_content_type')), 'mail hooks are removed after sending');
    wp_mail('other@example.test', 'Unrelated', 'Plain message');
    $unrelated = end($bbe_captured_mail);
    bbe_email_check($unrelated['content_type'] === 'text/plain' && $unrelated['from'] !== 'noreply@example.test' && empty($unrelated['reply_to']) && empty($unrelated['attachments']), 'unrelated WordPress mail is not affected');
    $phpmailer->raise_exception = true;
    try {
        $plugin->notifications->send_guest_confirmation($booking, $property);
        throw new RuntimeException('Expected fixture mail failure was not thrown');
    } catch (RuntimeException $error) {
        bbe_email_check($error->getMessage() === 'Fixture mail failure', 'mail exception propagated');
    }
    $phpmailer->raise_exception = false;
    bbe_email_check(!has_action('phpmailer_init', array($plugin->notifications, 'config_sender')) && !has_filter('wp_mail_content_type', array($plugin->notifications, 'set_html_content_type')), 'mail hooks also cleaned up after exception');
    echo "Email notification integration: {$checks} assertions passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
