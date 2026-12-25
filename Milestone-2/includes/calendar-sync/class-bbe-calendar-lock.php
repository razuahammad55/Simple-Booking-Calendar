<?php
/**
 * Short-lived, database-backed locks for calendar operations.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Calendar_Lock {

    const LOCK_SECONDS = 300;

    /**
     * Acquire a per-suite lock using the unique option_name index.
     *
     * add_option() is not a mutex: WordPress uses an INSERT ... ON DUPLICATE
     * KEY UPDATE after a separate existence check, so concurrent callers can
     * both succeed. A plain INSERT can have only one winner, even when the
     * site uses a persistent object cache or more than one PHP worker.
     *
     * @return string|false Opaque ownership value, or false when busy.
     */
    public static function acquire($post_id, $scope) {
        global $wpdb;

        $name = self::name($post_id, $scope);
        if (!$name) {
            return false;
        }
        $value = time() . ':' . strtolower(wp_generate_password(32, false, false));
        if (self::insert($name, $value)) {
            return $value;
        }

        // Read directly rather than through an object cache. A stale lock is
        // removed only if it still has the exact value that we observed.
        $old = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));
        $parts = explode(':', (string) $old, 2);
        if (count($parts) === 2 && ctype_digit($parts[0]) && (int) $parts[0] < time() - self::LOCK_SECONDS) {
            self::delete($name, $old);
            if (self::insert($name, $value)) {
                return $value;
            }
        }
        return false;
    }

    /** Check the database, not the object cache, before a critical write. */
    public static function owns($post_id, $scope, $value) {
        global $wpdb;

        $name = self::name($post_id, $scope);
        if (!$name || !is_string($value) || $value === '') {
            return false;
        }
        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ));
        return is_string($current) && $current === $value;
    }

    /** Release only the lock owned by this caller. */
    public static function release($post_id, $scope, $value) {
        $name = self::name($post_id, $scope);
        if ($name && is_string($value) && $value !== '') {
            self::delete($name, $value);
        }
    }

    private static function name($post_id, $scope) {
        $post_id = (int) $post_id;
        if (!$post_id || !is_string($scope) || !preg_match('/^[a-z0-9_]{1,32}$/', $scope)) {
            return '';
        }
        return 'bbe_calendar_lock_' . $post_id . '_' . $scope;
    }

    private static function insert($name, $value) {
        global $wpdb;

        // A duplicate key is an expected busy result, not a database error to
        // expose in the page or logs. Restore the previous setting afterwards.
        $suppress = $wpdb->suppress_errors(true);
        try {
            $inserted = $wpdb->insert($wpdb->options, array(
                'option_name'  => $name,
                'option_value' => $value,
                'autoload'     => 'no',
            ), array('%s', '%s', '%s'));
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        self::clear_cache($name);
        return $inserted === 1;
    }

    private static function delete($name, $value) {
        global $wpdb;

        $wpdb->delete($wpdb->options, array('option_name' => $name, 'option_value' => $value), array('%s', '%s'));
        self::clear_cache($name);
    }

    private static function clear_cache($name) {
        wp_cache_delete($name, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$name])) {
            unset($notoptions[$name]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }
}
