<?php
/**
 * Public suite archive and reusable suite-grid shortcode.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Suite_Listing {

    const PER_PAGE = 9;
    const SHORTCODE_PAGE_VAR = 'bbe_suites_page';

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_action('pre_get_posts', array($this, 'configure_archive'), 20);
        add_filter('template_include', array($this, 'archive_template'));
        add_action('wp_enqueue_scripts', array($this, 'register_assets'));
        add_shortcode('bluebird_suites', array($this, 'render_shortcode'));
        add_shortcode('bbe_suites', array($this, 'render_shortcode'));
    }

    /** Limit only the main public suite archive; do not alter other queries. */
    public function configure_archive($query) {
        if (is_admin() || !$query->is_main_query() || !$query->is_post_type_archive(BBE_POST_TYPE) || $query->is_feed() || $query->is_search()) {
            return;
        }

        $query->set('posts_per_page', self::PER_PAGE);
        $query->set('posts_per_archive_page', self::PER_PAGE);
        $query->set('nopaging', false);
        $query->set('no_found_rows', false);
        $query->set('post_status', 'publish');
        $query->set('orderby', array('date' => 'DESC', 'ID' => 'DESC'));
        $query->set('ignore_sticky_posts', true);
    }

    /** Always use the plugin's suite archive, without an extra setting. */
    public function archive_template($template) {
        if (is_post_type_archive(BBE_POST_TYPE) && !is_feed() && !is_search()) {
            return BBE_PLUGIN_DIR . 'public/views/archive-suites.php';
        }

        return $template;
    }

    /** Register the small listing stylesheet separately from the booking widget. */
    public function register_assets() {
        $relative = 'public/css/suites.css';
        $path = BBE_PLUGIN_DIR . $relative;
        $version = BBE_VERSION . '.' . (file_exists($path) ? filemtime($path) : 0);
        wp_register_style('bbe-suites', BBE_PLUGIN_URL . $relative, array(), $version);

        if (is_post_type_archive(BBE_POST_TYPE) && !is_feed() && !is_search()) {
            wp_enqueue_style('bbe-suites');
        } elseif (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post && (has_shortcode($post->post_content, 'bluebird_suites') || has_shortcode($post->post_content, 'bbe_suites'))) {
                wp_enqueue_style('bbe-suites');
            }
        }
    }

    /** Also supports shortcodes rendered dynamically by page builders/widgets. */
    private function enqueue_assets() {
        if (!wp_style_is('bbe-suites', 'registered')) {
            $this->register_assets();
        }
        wp_enqueue_style('bbe-suites');
    }

    /** Render the paginated grid, or a fixed number of the newest suites. */
    public function render_shortcode($atts = array(), $content = null, $tag = 'bluebird_suites') {
        $atts = shortcode_atts(array('limit' => ''), (array) $atts, $tag);
        $raw_limit = isset($atts['limit']) && is_scalar($atts['limit']) ? trim((string) $atts['limit']) : '';
        // A positive limit is a fixed, unpaginated selection. Keep the
        // existing maximum of nine cards per grid; invalid values use the
        // regular paginated shortcode instead.
        $limit = ctype_digit($raw_limit) && (int) $raw_limit > 0
            ? min((int) $raw_limit, self::PER_PAGE) : 0;

        $page = 1;
        // A fixed selection always shows the newest suites, even when another
        // grid on the same page has a pagination argument in the URL.
        if (!$limit && isset($_GET[self::SHORTCODE_PAGE_VAR]) && is_scalar($_GET[self::SHORTCODE_PAGE_VAR])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $page = max(1, absint(wp_unslash($_GET[self::SHORTCODE_PAGE_VAR]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        $args = array(
            'post_type'           => BBE_POST_TYPE,
            'post_status'         => 'publish',
            'posts_per_page'      => $limit ? $limit : self::PER_PAGE,
            'paged'               => $page,
            'orderby'             => array('date' => 'DESC', 'ID' => 'DESC'),
            'ignore_sticky_posts' => true,
        );
        if ($limit) {
            $args['no_found_rows'] = true;
        }
        $query = new WP_Query($args);
        // A theme may override secondary query limits. Never render more than
        // the requested fixed selection even if its query fetched extra posts.
        if ($limit && is_array($query->posts) && count($query->posts) > $limit) {
            $query->posts = array_slice($query->posts, 0, $limit);
            $query->post_count = count($query->posts);
        }

        // WordPress does not calculate found rows for an empty out-of-range
        // page. Query page one only in that case, then show the last page if
        // a stale link points past the end after suites have been removed.
        if (!$limit && empty($query->posts) && $page > 1) {
            $args['paged'] = 1;
            $first = new WP_Query($args);
            $page = max(1, (int) $first->max_num_pages);
            if ($page === 1) {
                $query = $first;
            } else {
                $args['paged'] = $page;
                $query = new WP_Query($args);
            }
        }

        return $this->render_grid($query, $page, false, !$limit);
    }

    /** Render the main query using the same cards as the shortcode. */
    public function render_archive($query) {
        $page = max(1, (int) $query->get('paged'));
        return $this->render_grid($query, $page, true);
    }

    /** Preserve the header/footer selected in a block theme's archive template. */
    public function render_block_theme_part($area) {
        global $_wp_current_template_content;
        $area = $area === 'footer' ? 'footer' : 'header';
        if (!empty($_wp_current_template_content) && function_exists('parse_blocks')) {
            $block = $this->find_theme_region(parse_blocks($_wp_current_template_content), $area);
            if ($block) {
                $html = render_block($block);
                if ($html !== '') {
                    return $html;
                }
            }
        }

        // Conventional default when no matching part is present in the template.
        return do_blocks('<!-- wp:template-part {"slug":"' . $area . '"} /-->');
    }

    /** Find a selected part, pattern or semantic header/footer, including wrappers. */
    private function find_theme_region($blocks, $area, $visited_patterns = array()) {
        foreach ($blocks as $block) {
            $attributes = isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : array();
            $block_name = isset($block['blockName']) ? $block['blockName'] : '';
            $tag = isset($attributes['tagName']) && is_string($attributes['tagName']) ? strtolower($attributes['tagName']) : '';
            if ($tag === $area) {
                return $block;
            }
            // A heading inside the main archive content is not the site header.
            if ($tag === 'main') {
                continue;
            }
            if ($block_name === 'core/template-part') {
                $slug = isset($attributes['slug']) && is_string($attributes['slug']) ? $attributes['slug'] : '';
                $part_area = isset($attributes['area']) && is_string($attributes['area']) ? $attributes['area'] : '';
                if ($part_area === '' && $slug !== '' && function_exists('get_block_template')) {
                    $part = get_block_template(get_stylesheet() . '//' . $slug, 'wp_template_part');
                    $part_area = $part && !empty($part->area) ? $part->area : '';
                }
                if ($part_area === $area || ($slug === $area && ($part_area === '' || $part_area === 'uncategorized'))) {
                    return $block;
                }
            }
            // Some block themes place a registered header/footer pattern
            // directly in the template rather than in a template part.
            if ($block_name === 'core/pattern' && !empty($attributes['slug']) && is_string($attributes['slug']) && class_exists('WP_Block_Patterns_Registry')) {
                $slug = $attributes['slug'];
                if (!isset($visited_patterns[$slug])) {
                    $visited_patterns[$slug] = true;
                    $pattern = WP_Block_Patterns_Registry::get_instance()->get_registered($slug);
                    if (is_array($pattern)) {
                        $categories = isset($pattern['categories']) ? (array) $pattern['categories'] : array();
                        if (in_array($area, $categories, true)) {
                            return $block;
                        }
                        if (!empty($pattern['content']) && is_string($pattern['content']) && $this->find_theme_region(parse_blocks($pattern['content']), $area, $visited_patterns)) {
                            return $block;
                        }
                    }
                }
            }
            if (!empty($block['innerBlocks'])) {
                $found = $this->find_theme_region($block['innerBlocks'], $area, $visited_patterns);
                if ($found) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Render without changing the global post, so a shortcode embedded in a
     * page or a widget cannot interfere with the surrounding theme loop.
     */
    private function render_grid($query, $page, $archive, $show_pagination = true) {
        $this->enqueue_assets();
        $accent = sanitize_hex_color($this->plugin->settings->get('brand_accent', '#2c3b91'));
        $accent = $accent ? $accent : '#2c3b91';
        $pagination = $show_pagination ? $this->pagination($query, $page, $archive) : '';

        ob_start();
        include BBE_PLUGIN_DIR . 'public/views/suite-grid.php';
        return ob_get_clean();
    }

    /** Pagination for the native archive or the independent shortcode query. */
    private function pagination($query, $page, $archive) {
        $total = (int) $query->max_num_pages;
        if ($total <= 1) {
            return '';
        }

        $args = array(
            'current'   => $page,
            'total'     => $total,
            'type'      => 'list',
            'mid_size'  => 1,
            'prev_text' => '&larr; ' . esc_html__('Previous', 'bluebird-booking'),
            'next_text' => esc_html__('Next', 'bluebird-booking') . ' &rarr;',
        );
        if (!$archive) {
            // Keep the host page and its other query arguments intact. The
            // archive instead uses WordPress's canonical native page URLs.
            $args['base'] = add_query_arg(self::SHORTCODE_PAGE_VAR, '%#%');
            $args['format'] = '';
        }

        return paginate_links($args);
    }

    /** Prepare and render one suite card. */
    private function render_card($post) {
        $post = get_post($post);
        if (!$post) {
            return;
        }

        $post_id = (int) $post->ID;
        $property = $this->plugin->properties->get_by_post_id($post_id);
        $title = get_the_title($post_id);
        $url = get_permalink($post_id);
        $description = $this->description($post);

        $nights = $property && (int) $property->min_nights > 0 ? (int) $property->min_nights : 0;
        $bedrooms = $property && get_post_meta($post_id, BBE_CPT::META_BEDROOMS_UNSET, true) !== '1'
            ? $this->format_number($property->bedrooms) : '—';
        $bathrooms = $this->format_number(get_post_meta($post_id, BBE_CPT::META_BATHROOMS, true));
        $size = $this->format_number(get_post_meta($post_id, BBE_CPT::META_SUITE_SIZE, true));
        $guests = $property ? $this->format_number($property->max_guests) : '—';

        $rate_value = get_post_meta($post_id, BBE_CPT::META_RATE, true);
        $rate = $this->format_number($rate_value);
        if ($rate !== '—') {
            $rate = $this->plugin->settings->get('currency_symbol', '$') . $rate;
        }

        // Count only existing image attachments in the Media Gallery. The
        // featured image is included only if it is also in that gallery.
        $gallery = array();
        foreach ($this->plugin->cpt->get_gallery_ids($post_id) as $attachment_id) {
            if ($attachment_id > 0 && wp_attachment_is_image($attachment_id) && wp_get_attachment_image_url($attachment_id, 'thumbnail')) {
                $gallery[] = $attachment_id;
            }
        }
        $photo_count = count($gallery);
        $previews = array_slice($gallery, 0, 2);

        include BBE_PLUGIN_DIR . 'public/views/suite-card.php';
    }

    /** Plain text from the main content, not the excerpt or rendered widget. */
    private function description($post) {
        if (post_password_required($post)) {
            return '';
        }

        $text = strip_shortcodes($post->post_content);
        $text = preg_replace('~</(?:p|div|h[1-6]|li|blockquote)>|<br\s*/?>~i', ' ', $text);
        $text = wp_strip_all_tags($text, true);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, get_bloginfo('charset') ?: 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', trim($text));
        if (!is_string($text)) {
            return '';
        }

        // 67 Unicode characters plus the ellipsis keeps the entire label at
        // most 70 characters, without splitting a multi-byte character.
        if (preg_match('/^(.{67})./us', $text, $match)) {
            return rtrim($match[1]) . '...';
        }
        return $text;
    }

    /** Format actual stored values, displaying a dash for missing data. */
    private function format_number($value) {
        if ($value === '' || $value === null || !is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
            return '—';
        }

        $number = round((float) $value, 2);
        return number_format_i18n($number, fmod($number, 1) === 0.0 ? 0 : 2);
    }
}
