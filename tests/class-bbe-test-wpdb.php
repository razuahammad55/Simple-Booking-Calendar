<?php
/**
 * Minimal in-memory $wpdb double for sync tests.
 *
 * Supports only the queries BBE_Ical_Sync issues.
 *
 * @package Bluebird_Booking
 */

class BBE_Test_WPDB {

    public $prefix   = 'wp_';
    public $insert_id = 0;
    public $rows     = array();

    private $next_id = 1;

    public function prepare($query, ...$args) {
        if (isset($args[0]) && is_array($args[0])) {
            $args = $args[0];
        }

        // Replace placeholders in order: %d, %s, %f.
        $query = preg_replace_callback('/%[dsf]/', function () use (&$args) {
            $value = array_shift($args);
            return is_numeric($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
        }, $query);

        return $query;
    }

    public function esc_like($text) {
        return addcslashes($text, '_%\\');
    }

    public function insert($table, $data, $format = null) {
        $row = $data;
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        $this->insert_id = $row['id'];
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null) {
        if (!isset($this->rows[$where['id']])) {
            return 0;
        }
        foreach ($data as $key => $value) {
            $this->rows[$where['id']][$key] = $value;
        }
        return 1;
    }

    public function delete($table, $where, $format = null) {
        if (!isset($this->rows[$where['id']])) {
            return 0;
        }
        unset($this->rows[$where['id']]);
        return 1;
    }

    public function get_results($query) {
        $out = array();

        // WHERE property_id = N AND source = 'x'
        if (preg_match("/property_id\s*=\s*(\d+)\s+AND\s+source\s*=\s*'([^']*)'/", $query, $m)) {
            foreach ($this->rows as $row) {
                if ((int) $row['property_id'] === (int) $m[1] && $row['source'] === $m[2]) {
                    $out[] = (object) $row;
                }
            }
            return $out;
        }

        // WHERE property_id = N AND source LIKE 'ical:%'
        if (preg_match("/property_id\s*=\s*(\d+)\s+AND\s+source\s+LIKE\s+'([^']*)'/", $query, $m)) {
            $prefix = str_replace('%', '', $m[2]);
            foreach ($this->rows as $row) {
                if ((int) $row['property_id'] === (int) $m[1] && strpos($row['source'], $prefix) === 0) {
                    $out[] = (object) $row;
                }
            }
            return $out;
        }

        foreach ($this->rows as $row) {
            $out[] = (object) $row;
        }

        return $out;
    }

    public function get_var($query) {
        return null;
    }

    public function get_col($query) {
        return array();
    }

    public function query($query) {
        if (preg_match("/DELETE FROM \S+ WHERE property_id = (\d+) AND source LIKE '([^']*)'/", $query, $m)) {
            $prefix = str_replace('%', '', $m[2]);
            $count  = 0;
            foreach ($this->rows as $id => $row) {
                if ((int) $row['property_id'] === (int) $m[1] && strpos($row['source'], $prefix) === 0) {
                    unset($this->rows[$id]);
                    $count++;
                }
            }
            return $count;
        }

        return 0;
    }
}

/**
 * Fake plugin container.
 */
class BBE_Test_Plugin {
    public $db;
    public $properties;
    public $cpt;

    public function __construct($wpdb) {
        $this->db = (object) array('blocked_table' => 'wp_bbe_blocked_dates');
        $this->db->blocked_table = 'wp_bbe_blocked_dates';

        $plugin       = $this;
        $this->properties = new class($plugin) {
            private $plugin;
            public function __construct($plugin) { $this->plugin = $plugin; }
            public function get_all($enabled = false) {
                return array((object) array('id' => 5, 'post_id' => 55, 'name' => 'Blue Sky Suite', 'slug' => 'blue-sky'));
            }
            public function get($id) {
                return (object) array('id' => 5, 'post_id' => 55, 'name' => 'Blue Sky Suite', 'slug' => 'blue-sky');
            }
        };

        $this->cpt = new class() {
            private $state = array();
            public function get_feeds($post_id) { return $GLOBALS['bbe_test_feeds']; }
            public function get_feed_state($post_id) { return $this->state; }
            public function set_feed_state($post_id, $feed_id, $data) { $this->state[$feed_id] = $data; return true; }
            public function state() { return $this->state; }
        };
    }
}
