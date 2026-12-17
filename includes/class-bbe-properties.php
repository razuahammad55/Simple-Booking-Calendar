<?php
/**
 * Properties (suites) model.
 *
 * The CPT is the source of truth for the *content* of a suite (name,
 * description, photo). This class holds the bookable configuration:
 * the iCal connections, the export token, and the numeric ID that
 * bookings and blocked dates point at.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Properties {

    /** Path segment of the public iCal feed: /calendar/<token>.ics */
    const EXPORT_PATH = 'calendar';

    /** @var Bluebird_Booking */
    private $plugin;

    /** @var string */
    public $table;

    public function __construct($plugin) {
        $this->plugin = $plugin;
        $this->table  = $plugin->db->properties_table;
    }

    /**
     * Generate a cryptographically strong export token.
     */
    public static function generate_token() {
        if (function_exists('random_bytes')) {
            return bin2hex(random_bytes(20)); // 40 hex chars.
        }
        return wp_generate_password(40, false, false);
    }

    /**
     * Create or update the property record for a CPT post.
     *
     * @param int    $post_id Suite post ID.
     * @param string $name    Suite name.
     * @return int Property ID.
     */
    public function sync_from_post($post_id, $name = '') {
        global $wpdb;

        $post_id = intval($post_id);
        $name    = $name !== '' ? $name : get_the_title($post_id);
        $slug    = get_post_field('post_name', $post_id);
        if (!$slug) {
            $slug = 'suite-' . $post_id;
        }

        $existing = $this->get_by_post_id($post_id);

        if ($existing) {
            $wpdb->update(
                $this->table,
                array('name' => $name, 'slug' => $slug),
                array('post_id' => $post_id),
                array('%s', '%s'),
                array('%d')
            );

            // Slug collisions on rename: fall back to the unique-safe slug.
            if ($wpdb->last_error) {
                $wpdb->update(
                    $this->table,
                    array('name' => $name, 'slug' => $slug . '-' . $post_id),
                    array('post_id' => $post_id),
                    array('%s', '%s'),
                    array('%d')
                );
            }

            return intval($existing->id);
        }

        // Ensure a unique slug and token.
        $slug = $this->unique_slug($slug);
        $wpdb->insert(
            $this->table,
            array(
                'post_id'    => $post_id,
                'name'       => $name,
                'slug'       => $slug,
                'token'      => self::generate_token(),
                'sort_order' => intval(get_post_field('menu_order', $post_id)),
                'enabled'    => 1,
            ),
            array('%d', '%s', '%s', '%s', '%d', '%d')
        );

        return intval($wpdb->insert_id);
    }

    /**
     * Make a slug unique across properties.
     */
    private function unique_slug($slug, $ignore_id = 0) {
        global $wpdb;

        $base = sanitize_title($slug) ?: 'suite';
        $try  = $base;
        $i    = 2;

        while (true) {
            $found = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$this->table} WHERE slug = %s AND id != %d",
                    $try,
                    intval($ignore_id)
                )
            );
            if (!$found) {
                return $try;
            }
            $try = $base . '-' . $i;
            $i++;
        }
    }

    /**
     * Get a property by ID.
     */
    public function get($property_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", intval($property_id))
        );
    }

    /**
     * Get a property by CPT post ID.
     */
    public function get_by_post_id($post_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE post_id = %d", intval($post_id))
        );
    }

    /**
     * Get a property by slug (used by the shortcode).
     */
    public function get_by_slug($slug) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE slug = %s", sanitize_title($slug))
        );
    }

    /**
     * Get a property by export token (used by the iCal feed).
     */
    public function get_by_token($token) {
        global $wpdb;

        if (empty($token)) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE token = %s", sanitize_text_field($token))
        );
    }

    /**
     * All properties.
     *
     * Every suite is bookable: there is no per-suite switch. A date becomes
     * unavailable only through a booking, a manual block or an imported
     * calendar event. The `enabled` column is retained for schema
     * compatibility but no longer filters anything, so a suite left switched
     * off by the removed checkbox can never become unreachable.
     *
     * @param bool $enabled_only Retained for existing callers; ignored.
     */
    public function get_all($enabled_only = false) {
        global $wpdb;

        return $wpdb->get_results("SELECT * FROM {$this->table} ORDER BY sort_order ASC, id ASC");
    }

    /**
     * The default property (first suite by sort order).
     */
    public function get_default() {
        $all = $this->get_all(true);

        return !empty($all) ? $all[0] : null;
    }

    /**
     * Resolve a property from mixed input: ID, slug, or empty (default).
     *
     * @param mixed $identifier Numeric ID, slug, or '' for default.
     * @return object|null
     */
    public function resolve($identifier) {
        if (is_object($identifier) && isset($identifier->id)) {
            return $identifier;
        }

        if (is_numeric($identifier) && intval($identifier) > 0) {
            $prop = $this->get(intval($identifier));
            if ($prop) {
                return $prop;
            }
        }

        if (is_string($identifier) && $identifier !== '') {
            $prop = $this->get_by_slug($identifier);
            if ($prop) {
                return $prop;
            }
        }

        return $this->get_default();
    }

    /**
     * Update bookable settings for a property.
     */
    public function update($property_id, $data) {
        global $wpdb;

        $fields = array();
        $format = array();

        if (isset($data['name'])) {
            $fields['name'] = sanitize_text_field($data['name']);
            $format[] = '%s';
        }
        if (isset($data['max_guests'])) {
            $fields['max_guests'] = max(1, intval($data['max_guests']));
            $format[] = '%d';
        }
        if (isset($data['min_nights'])) {
            $fields['min_nights'] = max(1, intval($data['min_nights']));
            $format[] = '%d';
        }
        if (isset($data['bedrooms'])) {
            $fields['bedrooms'] = max(0, intval($data['bedrooms']));
            $format[] = '%d';
        }
        if (isset($data['location'])) {
            $fields['location'] = sanitize_text_field($data['location']);
            $format[] = '%s';
        }
        if (isset($data['sort_order'])) {
            $fields['sort_order'] = intval($data['sort_order']);
            $format[] = '%d';
        }
        if (isset($data['enabled'])) {
            $fields['enabled'] = $data['enabled'] ? 1 : 0;
            $format[] = '%d';
        }
        if (isset($data['slug'])) {
            $fields['slug'] = $this->unique_slug(sanitize_title($data['slug']), $property_id);
            $format[] = '%s';
        }

        if (empty($fields)) {
            return false;
        }

        return $wpdb->update($this->table, $fields, array('id' => intval($property_id)), $format, array('%d'));
    }

    /**
     * Rotate a property's export token. Old URL stops working immediately.
     */
    public function regenerate_token($property_id) {
        global $wpdb;

        $token = self::generate_token();

        $wpdb->update(
            $this->table,
            array('token' => $token),
            array('id' => intval($property_id)),
            array('%s'),
            array('%d')
        );

        return $token;
    }

    /**
     * Delete a property and every row that belongs to it.
     */
    public function delete($property_id) {
        global $wpdb;

        $property_id = intval($property_id);

        $wpdb->delete($this->plugin->db->bookings_table, array('property_id' => $property_id), array('%d'));
        $wpdb->delete($this->plugin->db->blocked_table, array('property_id' => $property_id), array('%d'));

        return $wpdb->delete($this->table, array('id' => $property_id), array('%d'));
    }

    /**
     * The public booking key used in shortcodes (slug).
     */
    public function get_public_key($property) {
        if (!is_object($property)) {
            return '';
        }

        return !empty($property->slug) ? $property->slug : (string) $property->id;
    }

    /**
     * The public export URL for a property.
     */
    /**
     * Public .ics URL for a property.
     *
     * Airbnb and VRBO reject a feed whose path carries a query string, so the
     * token lives in a real path segment and the URL ends in .ics. The
     * ?bbe_ical=<token> form still works so existing subscriptions do not
     * break, but this is the URL shown and copied in the admin.
     *
     * @param object $property
     * @return string
     */
    public function get_export_url($property) {
        if (!is_object($property) || empty($property->token)) {
            return '';
        }

        return home_url('/' . self::EXPORT_PATH . '/' . $property->token . '.ics');
    }
}
