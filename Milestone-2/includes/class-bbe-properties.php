<?php
/**
 * Properties (suites) model.
 *
 * The CPT is the source of truth for the *content* of a suite (name,
 * description, photo). This class holds the bookable configuration:
 * capacity and the numeric ID that bookings and blocked dates point at.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Properties {

    const EXPORT_PATH = 'calendar';
    const TOKEN_META = '_bbe_ical_export_token';
    const LEGACY_TOKEN_META = '_bbe_calendar_export_token';

    /** @var Bluebird_Booking */
    private $plugin;

    /** @var string */
    public $table;

    public function __construct($plugin) {
        $this->plugin = $plugin;
        $this->table  = $plugin->db->properties_table;
    }

    /**
     * Create or update the property record for a CPT post.
     *
     * @param int    $post_id Suite post ID.
     * @param string $name    Suite name.
     * @return int Property ID.
     */
    public function save_from_post($post_id, $name = '') {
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

        $slug = $this->unique_slug($slug);
        $data = array(
            'post_id'    => $post_id,
            'name'       => $name,
            'slug'       => $slug,
            'sort_order' => intval(get_post_field('menu_order', $post_id)),
        );
        $formats = array('%d', '%s', '%s', '%d');

        // Sites upgraded from 1.5.1 still have its UNIQUE token column.
        // Supplying a token avoids duplicate empty values for new suites;
        // fresh 1.5.4/1.5.5 tables do not need an extra column.
        $wpdb->get_results("SELECT * FROM {$this->table} LIMIT 0");
        $columns = (array) $wpdb->get_col_info('name');
        if (in_array('token', $columns, true)) {
            $data['token'] = wp_generate_password(40, false, false);
            $formats[] = '%s';
        }
        $wpdb->insert($this->table, $data, $formats);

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

    /** Find the suite for a private 1.5.1-style export token. */
    public function get_by_token($token) {
        global $wpdb;

        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) {
            return null;
        }
        $property = $wpdb->get_row($wpdb->prepare(
            "SELECT p.* FROM {$this->table} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.post_id
             WHERE m.meta_key = %s AND m.meta_value = %s LIMIT 1",
            self::TOKEN_META,
            $token
        ));
        if (!$property) {
            return null;
        }
        // WordPress databases commonly use case-insensitive collations.
        $saved = (string) get_post_meta($property->post_id, self::TOKEN_META, true);
        return $saved !== '' && hash_equals($saved, $token) ? $property : null;
    }

    /**
     * Keep a 1.5.1 property-table token if present, otherwise keep the 1.5.5
     * token, and only generate a new one for a suite without either.
     */
    public function ensure_export_token($property) {
        if (!is_object($property) || empty($property->post_id)) {
            return '';
        }
        $post_id = (int) $property->post_id;
        $token = (string) get_post_meta($post_id, self::TOKEN_META, true);
        if ($token !== '') {
            return $token;
        }

        $lock = $this->plugin->ical_sync->acquire_lock($post_id);
        if (!$lock) {
            return '';
        }
        try {
            $token = (string) get_post_meta($post_id, self::TOKEN_META, true);
            if ($token === '') {
                $old = !empty($property->token) ? (string) $property->token : (string) get_post_meta($post_id, self::LEGACY_TOKEN_META, true);
                $token = preg_match('/^[A-Za-z0-9_-]{16,64}$/', $old) ? $old : wp_generate_password(40, false, false);
                update_post_meta($post_id, self::TOKEN_META, $token);
                if ((string) get_post_meta($post_id, self::TOKEN_META, true) !== $token) {
                    return '';
                }
            }
            return $token;
        } finally {
            $this->plugin->ical_sync->release_lock($post_id, $lock);
        }
    }

    /** New path form shown after publication; old 1.5.5 links remain valid. */
    public function get_export_url($property) {
        if (!is_object($property) || get_post_status($property->post_id) !== 'publish') {
            return '';
        }
        $token = $this->ensure_export_token($property);
        return $token !== '' ? home_url('/' . self::EXPORT_PATH . '/' . $token . '.ics') : '';
    }

    /** Invalidate the current path and the old 1.5.5 query-string link. */
    public function regenerate_token($property) {
        if (!is_object($property) || empty($property->post_id)) {
            return false;
        }
        $post_id = (int) $property->post_id;
        $lock = $this->plugin->ical_sync->acquire_lock($post_id);
        if (!$lock) {
            return false;
        }
        try {
            delete_post_meta($post_id, self::LEGACY_TOKEN_META);
            if ((string) get_post_meta($post_id, self::LEGACY_TOKEN_META, true) !== '') {
                return false;
            }
            $token = wp_generate_password(40, false, false);
            update_post_meta($post_id, self::TOKEN_META, $token);
            return (string) get_post_meta($post_id, self::TOKEN_META, true) === $token ? $token : false;
        } finally {
            $this->plugin->ical_sync->release_lock($post_id, $lock);
        }
    }

    /**
     * All properties.
     *
     * Every suite is bookable unless a date is booked or blocked.
     */
    public function get_all() {
        global $wpdb;

        return $wpdb->get_results("SELECT * FROM {$this->table} ORDER BY sort_order ASC, id ASC");
    }

    /**
     * The default property (first suite by sort order).
     */
    public function get_default() {
        $all = $this->get_all();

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
        if (isset($data['sort_order'])) {
            $fields['sort_order'] = intval($data['sort_order']);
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
}
