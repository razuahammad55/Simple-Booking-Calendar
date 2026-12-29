<?php
/**
 * Suite-listing regression tests. Run ONLY on a fresh disposable WordPress
 * installation. This creates suites, attachments and a Rooms page, changes
 * options and permalinks, and does not clean up.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    exit("Refusing to run without BBE_TEST_FIXTURE=true on a disposable site.\n");
}
if (!defined('ABSPATH')) {
    $root = getenv('WP_ROOT');
    if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        exit("Set WP_ROOT to a disposable WordPress installation.\n");
    }
    $_SERVER['REQUEST_URI'] = '/rooms/?campaign=summer';
    $_SERVER['HTTP_HOST'] = wp_test_host();
    require rtrim($root, '/') . '/wp-load.php';
}
function wp_test_host() {
    return getenv('WP_TEST_HOST') ?: 'example.test';
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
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
function listing_test($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function listing_dom($html) {
    $doc = new DOMDocument();
    // HTML5 elements such as article/nav are unknown to libxml's HTML4 parser.
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($doc);
}
function listing_nodes($xpath, $class) {
    return $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]');
}
function listing_image($name, $rgb) {
    $upload = wp_upload_dir();
    if (!empty($upload['error'])) {
        throw new RuntimeException($upload['error']);
    }
    $path = trailingslashit($upload['path']) . $name . '.jpg';
    $image = imagecreatetruecolor(720, 405);
    $color = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
    imagefilledrectangle($image, 0, 0, 720, 405, $color);
    imagejpeg($image, $path, 85);
    imagedestroy($image);
    $id = wp_insert_attachment(array(
        'post_title' => $name,
        'post_mime_type' => 'image/jpeg',
        'post_status' => 'inherit',
    ), $path);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));
    return (int) $id;
}
function listing_suite($number) {
    global $plugin;
    $date = sprintf('2024-01-%02d 12:00:00', $number);
    $post_id = wp_insert_post(array(
        'post_type' => BBE_POST_TYPE,
        'post_status' => 'draft',
        'post_title' => sprintf('Listing Fixture Suite %02d', $number),
        'post_content' => '<p>Sunlit sanctuary &amp; a private garden terrace with a beautiful view of the rolling countryside beyond.</p>[bluebird_booking]',
        'post_excerpt' => 'EXCERPT MUST NOT APPEAR',
        'post_date' => $date,
        'post_date_gmt' => $date,
    ), true);
    listing_test(!is_wp_error($post_id) && $post_id > 0, 'create suite ' . $number);
    update_post_meta($post_id, BBE_CPT::META_RATE, '300.50');
    update_post_meta($post_id, BBE_CPT::META_BATHROOMS, '1');
    update_post_meta($post_id, BBE_CPT::META_SUITE_SIZE, '680');
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $property_id = $plugin->properties->save_from_post($post_id);
    listing_test($property_id > 0 && get_post_status($post_id) === 'publish', 'publish suite and create property');
    $plugin->properties->update($property_id, array('bedrooms' => 2, 'max_guests' => 5, 'min_nights' => 3));
    return (int) $post_id;
}
try {
    $settings = (array) get_option('bbe_settings', array());
    $settings['auto_append_calendar'] = 1;
    $settings['currency_symbol'] = '$';
    $settings['brand_accent'] = '#2c3b91';
    update_option('bbe_settings', $settings);
    update_option('posts_per_rss', 7);
    listing_test(shortcode_exists('bluebird_suites') && shortcode_exists('bbe_suites'), 'both grid shortcodes registered');
    listing_test((int) wp_count_posts(BBE_POST_TYPE)->publish === 0, 'start with no published suites');
    $empty = do_shortcode('[bluebird_suites]');
    listing_test(strpos($empty, 'No suites are available right now.') !== false, 'empty grid has a useful message');
    listing_test(strpos($empty, 'bbe-suites-pagination') === false, 'empty grid has no pagination');
    $empty_limited = do_shortcode('[bluebird_suites limit="3"]');
    listing_test(strpos($empty_limited, 'No suites are available right now.') !== false && strpos($empty_limited, 'bbe-suites-pagination') === false, 'limited grid handles an empty site');

    $featured = listing_image('fixture-featured', array(160, 120, 90));
    $gallery1 = listing_image('fixture-gallery-1', array(80, 120, 90));
    $gallery2 = listing_image('fixture-gallery-2', array(120, 120, 160));
    $gallery3 = listing_image('fixture-gallery-3', array(160, 100, 100));
    listing_test($featured && $gallery1 && $gallery2 && $gallery3, 'create image attachments');
    $non_image = wp_insert_attachment(array('post_title' => 'Not an image', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit'));

    $suites = array();
    for ($i = 1; $i <= 19; $i++) {
        $suites[$i] = listing_suite($i);
        if ($i === 1) {
            $limited = listing_dom(do_shortcode('[bluebird_suites limit="3"]'));
            listing_test(listing_nodes($limited, 'bbe-suite-card')->length === 1 && listing_nodes($limited, 'bbe-suites-pagination')->length === 0, 'limit shows fewer cards when fewer suites exist');
        }
        if ($i === 9) {
            $html = do_shortcode('[bluebird_suites]');
            $xpath = listing_dom($html);
            listing_test(listing_nodes($xpath, 'bbe-suite-card')->length === 9, 'nine suites produce exactly nine cards');
            listing_test(listing_nodes($xpath, 'bbe-suites-pagination')->length === 0, 'pagination is hidden at nine suites');
            $archive_query = new WP_Query(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 9));
            $archive_html = $plugin->suite_listing->render_archive($archive_query);
            listing_test(listing_nodes(listing_dom($archive_html), 'bbe-suites-pagination')->length === 0, 'archive pagination is hidden at nine suites');
        }
        if ($i === 10) {
            $html = do_shortcode('[bluebird_suites]');
            $xpath = listing_dom($html);
            listing_test(listing_nodes($xpath, 'bbe-suite-card')->length === 9, 'ten suites still produce only nine cards');
            listing_test(listing_nodes($xpath, 'bbe-suites-pagination')->length === 1, 'pagination appears at ten suites');
            $archive_query = new WP_Query(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 9));
            $archive_html = $plugin->suite_listing->render_archive($archive_query);
            listing_test(listing_nodes(listing_dom($archive_html), 'bbe-suites-pagination')->length === 1, 'archive pagination appears at ten suites');
        }
    }

    set_post_thumbnail($suites[19], $featured);
    update_post_meta($suites[19], BBE_CPT::META_GALLERY, array($gallery1, $gallery2, $gallery3, $gallery1, $non_image, 99999999));
    set_post_thumbnail($suites[17], $featured);
    update_post_meta($suites[17], BBE_CPT::META_GALLERY, $featured . ',' . $gallery1);
    wp_update_post(array('ID' => $suites[17], 'post_content' => 'A short suite description without a shortcode.'));
    wp_update_post(array('ID' => $suites[15], 'post_content' => '<p>' . str_repeat('é', 80) . '</p>'));
    wp_update_post(array('ID' => $suites[18], 'post_password' => 'fixture-protected'));
    // Simulate a legacy published post without a linked property or details.
    global $wpdb;
    $missing_property = $plugin->properties->get_by_post_id($suites[16]);
    $wpdb->delete($plugin->properties->table, array('id' => $missing_property->id), array('%d'));
    delete_post_meta($suites[16], BBE_CPT::META_RATE);
    delete_post_meta($suites[16], BBE_CPT::META_BATHROOMS);
    delete_post_meta($suites[16], BBE_CPT::META_SUITE_SIZE);
    $draft = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'DRAFT SHOULD NOT APPEAR'));
    $private = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'private', 'post_title' => 'PRIVATE SHOULD NOT APPEAR'));

    $rooms = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rooms', 'post_name' => 'rooms', 'post_content' => 'Before [bluebird_suites] After'));
    $dynamic = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Dynamic Grid', 'post_name' => 'dynamic-grid', 'post_content' => 'Grid injected by a page builder.'));
    $limited_page = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Limited Grid', 'post_name' => 'limited-grid', 'post_content' => '[bluebird_suites limit="3"]'));
    listing_test($rooms > 0 && $dynamic > 0 && $limited_page > 0 && $draft > 0 && $private > 0, 'create test pages and non-public suites');
    update_option('permalink_structure', '/%postname%/');
    global $wp_rewrite;
    $wp_rewrite->init();
    $plugin->cpt->register_post_type();
    flush_rewrite_rules();

    // A block theme may select nonstandard, customized header/footer parts in
    // its archive template. Exercise those choices on the disposable site.
    $custom_block_parts = false;
    if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
        foreach (array('header', 'footer') as $area) {
            $part = wp_insert_post(array(
                'post_type' => 'wp_template_part',
                'post_status' => 'publish',
                'post_name' => 'bbe-fixture-' . $area,
                'post_title' => 'Fixture ' . $area,
                'post_content' => '<!-- wp:paragraph --><p>Fixture themed ' . $area . '</p><!-- /wp:paragraph -->',
            ), true);
            listing_test(!is_wp_error($part) && $part > 0, 'create customized block ' . $area);
            wp_set_object_terms($part, get_stylesheet(), 'wp_theme');
            wp_set_object_terms($part, $area, 'wp_template_part_area');
        }
        $template = wp_insert_post(array(
            'post_type' => 'wp_template',
            'post_status' => 'publish',
            'post_name' => 'archive-bbe_suite',
            'post_title' => 'Fixture suite archive',
            'post_content' => '<!-- wp:group {"tagName":"header","className":"bbe-fixture-header-wrapper"} --><header class="wp-block-group bbe-fixture-header-wrapper"><!-- wp:template-part {"slug":"bbe-fixture-header","tagName":"div","className":"bbe-fixture-header"} /--></header><!-- /wp:group -->'
                . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:group {"tagName":"footer"} --><footer class="wp-block-group">Not the site footer</footer><!-- /wp:group --></main><!-- /wp:group -->'
                . '<!-- wp:template-part {"slug":"bbe-fixture-footer","className":"bbe-fixture-footer"} /-->',
        ), true);
        listing_test(!is_wp_error($template) && $template > 0, 'create customized block archive');
        wp_set_object_terms($template, get_stylesheet(), 'wp_theme');
        $custom_block_parts = true;

        // Themes can use nested registered patterns instead of template parts.
        if (function_exists('register_block_pattern')) {
            register_block_pattern('bbe-fixture/header-inner', array(
                'title' => 'Fixture categorized header',
                'categories' => array('header'),
                'content' => '<!-- wp:paragraph --><p class="bbe-fixture-pattern-header">Pattern header</p><!-- /wp:paragraph -->',
            ));
            register_block_pattern('bbe-fixture/header-outer', array(
                'title' => 'Fixture nested header',
                'content' => '<!-- wp:pattern {"slug":"bbe-fixture/header-inner"} /-->',
            ));
            register_block_pattern('bbe-fixture/footer-pattern', array(
                'title' => 'Fixture semantic footer',
                'content' => '<!-- wp:group {"tagName":"footer","className":"bbe-fixture-pattern-footer"} --><footer class="wp-block-group bbe-fixture-pattern-footer"></footer><!-- /wp:group -->',
            ));
            global $_wp_current_template_content;
            $original_template_content = isset($_wp_current_template_content) ? $_wp_current_template_content : null;
            $_wp_current_template_content = '<!-- wp:pattern {"slug":"bbe-fixture/header-outer"} /-->';
            listing_test(strpos($plugin->suite_listing->render_block_theme_part('header'), 'bbe-fixture-pattern-header') !== false, 'nested categorized header pattern is preserved');
            $_wp_current_template_content = '<!-- wp:pattern {"slug":"bbe-fixture/footer-pattern"} /-->';
            listing_test(strpos($plugin->suite_listing->render_block_theme_part('footer'), 'bbe-fixture-pattern-footer') !== false, 'semantic footer pattern is preserved');
            $_wp_current_template_content = $original_template_content;
        }
    }

    // Make sure use inside a page never replaces the theme's global post.
    global $post;
    $post = get_post($rooms);
    $html = do_shortcode('[bluebird_suites]');
    $xpath = listing_dom($html);
    $cards = listing_nodes($xpath, 'bbe-suite-card');
    listing_test($cards->length === 9 && $post->ID === $rooms, 'first page has nine cards and preserves global post');
    listing_test(strpos($cards->item(0)->textContent, 'Listing Fixture Suite 19') !== false, 'newest suite appears first');
    listing_test(strpos($cards->item(8)->textContent, 'Listing Fixture Suite 11') !== false, 'page one ends with the eleventh suite');
    listing_test(strpos($html, 'DRAFT SHOULD NOT APPEAR') === false && strpos($html, 'PRIVATE SHOULD NOT APPEAR') === false, 'draft and private suites are excluded');
    listing_test(strpos($html, 'EXCERPT MUST NOT APPEAR') === false, 'card description never uses the excerpt');
    listing_test(strpos($html, '[bluebird_booking]') === false && strpos($html, 'bbe-booking-shell') === false, 'content shortcodes do not render the booking widget inside cards');
    $description = listing_nodes($xpath, 'bbe-suite-description')->item(0)->textContent;
    listing_test(mb_strlen($description, 'UTF-8') <= 70 && substr($description, -3) === '...', 'long description is at most 70 characters including ellipsis');
    listing_test(strpos($description, 'Sunlit sanctuary & a private garden') === 0, 'description is plain, decoded main content');
    listing_test(strpos($cards->item(1)->textContent, 'Sunlit sanctuary') === false, 'password-protected content is not exposed');
    listing_test(strpos($cards->item(2)->textContent, 'A short suite description without a shortcode.') !== false && strpos($cards->item(2)->textContent, '...') === false, 'short descriptions stay intact without an ellipsis');
    listing_test(strpos($cards->item(3)->textContent, 'Minimum stay unavailable') !== false && strpos($cards->item(3)->textContent, '—') !== false && strpos($cards->item(3)->textContent, '0 photos') !== false, 'missing property, rate and gallery have honest fallbacks');
    $unicode_description = (new DOMXPath($cards->item(4)->ownerDocument))->query('.//*[contains(concat(" ", normalize-space(@class), " "), " bbe-suite-description ")]', $cards->item(4))->item(0)->textContent;
    listing_test(mb_check_encoding($unicode_description, 'UTF-8') && mb_strlen($unicode_description, 'UTF-8') === 70 && substr($unicode_description, -3) === '...', 'long Unicode descriptions truncate without splitting characters');
    listing_test(strpos($cards->item(0)->textContent, '3-night min') !== false && strpos($cards->item(0)->textContent, '$300.50') !== false, 'minimum nights and price use stored values');
    listing_test(strpos($cards->item(0)->textContent, '3 photos') !== false, 'gallery count excludes duplicates, invalid IDs, non-images and the separate featured image');
    listing_test(strpos($cards->item(2)->textContent, '2 photos') !== false, 'featured image is counted when it is in the gallery');
    $first = $cards->item(0);
    $relative = new DOMXPath($first->ownerDocument);
    $feature_nodes = $relative->query('.//*[contains(concat(" ", normalize-space(@class), " "), " bbe-suite-featured ")]', $first);
    $preview_nodes = $relative->query('.//*[contains(concat(" ", normalize-space(@class), " "), " bbe-suite-photo-previews ")]//img', $first);
    listing_test($feature_nodes->length === 1 && strpos($feature_nodes->item(0)->getAttribute('src'), 'fixture-featured') !== false, 'large image comes from featured image');
    listing_test($preview_nodes->length === 2 && strpos($preview_nodes->item(0)->getAttribute('src'), 'fixture-gallery-1') !== false && strpos($preview_nodes->item(1)->getAttribute('src'), 'fixture-gallery-2') !== false, 'two small previews use the first gallery images');
    listing_test(strpos($first->textContent, 'Bedrooms') !== false && strpos($first->textContent, 'Bath') !== false && strpos($first->textContent, 'Sq Ft') !== false && strpos($first->textContent, 'Max Guests') !== false, 'all four metrics are shown');
    $explore = $relative->query('.//a[contains(concat(" ", normalize-space(@class), " "), " bbe-suite-explore ")]', $first)->item(0);
    listing_test($explore && $explore->getAttribute('href') === get_permalink($suites[19]), 'Explore Suite links to the individual suite');

    $limited_html = do_shortcode('[bluebird_suites limit="3"]');
    $limited_xpath = listing_dom($limited_html);
    $limited_cards = listing_nodes($limited_xpath, 'bbe-suite-card');
    listing_test($limited_cards->length === 3 && strpos($limited_cards->item(0)->textContent, 'Suite 19') !== false && strpos($limited_cards->item(2)->textContent, 'Suite 17') !== false, 'limit=3 shows only the three newest published suites');
    listing_test(listing_nodes($limited_xpath, 'bbe-suites-pagination')->length === 0 && strpos($limited_html, 'Suite 16') === false, 'limited grid has no pagination or extra suite');
    listing_test($post->ID === $rooms && strpos($limited_cards->item(0)->textContent, '3 photos') !== false, 'limited grid preserves the surrounding post and normal card content');
    $alias = listing_dom(do_shortcode('[bbe_suites limit="3"]'));
    listing_test(listing_nodes($alias, 'bbe-suite-card')->length === 3 && listing_nodes($alias, 'bbe-suites-pagination')->length === 0, 'shorter shortcode alias supports the same limit');
    $override = function ($query) {
        if (!$query->is_main_query() && $query->get('post_type') === BBE_POST_TYPE && (int) $query->get('posts_per_page') === 3) {
            $query->set('posts_per_archive_page', 4);
            $query->set('nopaging', true);
            $query->set('no_found_rows', false);
        }
    };
    add_action('pre_get_posts', $override, 5);
    $overridden = listing_dom(do_shortcode('[bluebird_suites limit="3"]'));
    remove_action('pre_get_posts', $override, 5);
    listing_test(listing_nodes($overridden, 'bbe-suite-card')->length === 3 && listing_nodes($overridden, 'bbe-suites-pagination')->length === 0, 'limit still displays only three when a theme overrides the secondary query');
    $one = listing_dom(do_shortcode('[bluebird_suites limit="1"]'));
    listing_test(listing_nodes($one, 'bbe-suite-card')->length === 1 && listing_nodes($one, 'bbe-suites-pagination')->length === 0, 'limit=1 shows one suite without pagination');
    $nine = listing_dom(do_shortcode('[bluebird_suites limit="9"]'));
    listing_test(listing_nodes($nine, 'bbe-suite-card')->length === 9 && listing_nodes($nine, 'bbe-suites-pagination')->length === 0, 'explicit limit=9 is fixed rather than paginated');
    $over = listing_dom(do_shortcode('[bluebird_suites limit="999999999999999999999999"]'));
    listing_test(listing_nodes($over, 'bbe-suite-card')->length === 9 && listing_nodes($over, 'bbe-suites-pagination')->length === 0, 'large limits are capped at nine without overflowing');
    foreach (array('0', '-3', '3.5', '3e2', 'invalid', '') as $invalid_limit) {
        $invalid = listing_dom(do_shortcode('[bluebird_suites limit="' . $invalid_limit . '"]'));
        listing_test(listing_nodes($invalid, 'bbe-suite-card')->length === 9 && listing_nodes($invalid, 'bbe-suites-pagination')->length === 1, 'invalid limit falls back to the paginated grid: ' . $invalid_limit);
    }
    $invalid = listing_dom($plugin->suite_listing->render_shortcode(array('limit' => array('3'))));
    listing_test(listing_nodes($invalid, 'bbe-suite-card')->length === 9 && listing_nodes($invalid, 'bbe-suites-pagination')->length === 1, 'non-scalar limit safely falls back to the paginated grid');

    $_GET['bbe_suites_page'] = '2';
    $_SERVER['REQUEST_URI'] = '/rooms/?campaign=summer&bbe_suites_page=2';
    $page2 = do_shortcode('[bbe_suites]');
    $xpath = listing_dom($page2);
    $cards = listing_nodes($xpath, 'bbe-suite-card');
    listing_test($cards->length === 9 && strpos($cards->item(0)->textContent, 'Suite 10') !== false && strpos($cards->item(8)->textContent, 'Suite 02') !== false, 'shortcode page two shows the next nine older suites');
    listing_test(strpos($page2, 'bbe_suites_page=3') !== false && strpos($page2, 'campaign=summer') !== false, 'shortcode pagination retains other query parameters');
    $mixed = listing_dom(do_shortcode('[bluebird_suites limit="3"][bluebird_suites]'));
    $mixed_cards = listing_nodes($mixed, 'bbe-suite-card');
    listing_test($mixed_cards->length === 12 && strpos($mixed_cards->item(0)->textContent, 'Suite 19') !== false && strpos($mixed_cards->item(2)->textContent, 'Suite 17') !== false && strpos($mixed_cards->item(3)->textContent, 'Suite 10') !== false, 'limited and paginated grids independently show the correct suites on page two');
    listing_test(listing_nodes($mixed, 'bbe-suites-pagination')->length === 1, 'only the unlimited grid gets pagination when both shortcodes share a page');
    $_GET['bbe_suites_page'] = '3';
    $_SERVER['REQUEST_URI'] = '/rooms/?bbe_suites_page=3';
    $xpath = listing_dom(do_shortcode('[bluebird_suites]'));
    $cards = listing_nodes($xpath, 'bbe-suite-card');
    listing_test($cards->length === 1 && strpos($cards->item(0)->textContent, 'Suite 01') !== false, 'shortcode page three shows the oldest suite');
    $_GET['bbe_suites_page'] = '999';
    $xpath = listing_dom(do_shortcode('[bluebird_suites]'));
    listing_test(listing_nodes($xpath, 'bbe-suite-card')->length === 1, 'out-of-range shortcode page falls back to the last page');
    $_GET['bbe_suites_page'] = array('2');
    $xpath = listing_dom(do_shortcode('[bluebird_suites]'));
    listing_test(listing_nodes($xpath, 'bbe-suite-card')->length === 9, 'invalid array page argument safely defaults to page one');
    unset($_GET['bbe_suites_page']);

    // Check the archive hook does not mutate a secondary query.
    $secondary = new WP_Query();
    $secondary->set('posts_per_page', 4);
    $plugin->suite_listing->configure_archive($secondary);
    listing_test($secondary->get('posts_per_page') === 4, 'unrelated secondary queries are unchanged');
    listing_test(wp_style_is('bbe-suites', 'enqueued'), 'shortcode enqueues its own stylesheet');
    listing_test(get_post_meta($suites[19], BBE_CPT::META_RATE, true) === '300.50', 'rendering does not rewrite suite data');

    file_put_contents(ABSPATH . '.bbe-listing-state.json', wp_json_encode(array(
        'rooms' => get_permalink($rooms),
        'dynamic' => get_permalink($dynamic),
        'limited' => get_permalink($limited_page),
        'archive' => get_post_type_archive_link(BBE_POST_TYPE),
        'featured_suite' => get_permalink($suites[19]),
        'auto_suite' => get_permalink($suites[17]),
        'custom_block_parts' => $custom_block_parts,
        'featured' => wp_get_attachment_image_url($featured, 'large'),
        'gallery1' => wp_get_attachment_image_url($gallery1, 'thumbnail'),
        'gallery2' => wp_get_attachment_image_url($gallery2, 'thumbnail'),
    )));
    echo "Suite listing: $checks assertions passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
