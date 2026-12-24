<?php
/**
 * Decorative icons for the two WordPress admin menu entries.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Menu_Icons {

    /** @var array Icon names, files, and the native Dashicons fallbacks. */
    private static $icons = array(
        'suites' => array(
            'name'     => 'bluebird-booking-admin/suites',
            'file'     => 'admin/icons/suites.svg',
            'fallback' => 'dashicons-building',
        ),
        'bookings' => array(
            'name'     => 'bluebird-booking-admin/bookings',
            'file'     => 'admin/icons/bookings.svg',
            'fallback' => 'dashicons-calendar-alt',
        ),
    );

    /** @var array SVG source cached for the current request. */
    private static $svg = array();

    /** @var array Icons successfully registered with WordPress. */
    private static $registered = array();

    /**
     * Register inline admin-menu SVGs where WordPress supports icon names.
     *
     * WordPress 7.1 has an icon registry but does not accept icon names in
     * the admin menu. wp_is_valid_icon_name() identifies the 7.2 menu API.
     */
    public static function register_icons() {
        if (!function_exists('wp_is_valid_icon_name') || !function_exists('wp_register_icon_collection') || !function_exists('wp_register_icon')) {
            return;
        }

        // Do not take over a collection that another plugin registered first.
        if (class_exists('WP_Icon_Collections_Registry') && WP_Icon_Collections_Registry::get_instance()->is_registered('bluebird-booking-admin')) {
            return;
        }

        $collection = wp_register_icon_collection('bluebird-booking-admin', array(
            'label'  => __('Bluebird Booking admin icons', 'bluebird-booking'),
            'public' => false,
        ));
        if (!$collection) {
            return;
        }

        foreach (self::$icons as $key => $icon) {
            $svg = self::svg($key);
            if ($svg === '') {
                continue;
            }

            $label = $key === 'suites'
                ? __('Suites', 'bluebird-booking')
                : __('Bluebird Booking', 'bluebird-booking');
            self::$registered[$key] = wp_register_icon($icon['name'], array(
                'label'   => $label,
                'content' => $svg,
            ));
        }
    }

    /**
     * Return a registered 7.2 icon name or the original Dashicon fallback.
     *
     * @param string $key suites or bookings.
     * @return string
     */
    public static function menu_icon($key) {
        if (!isset(self::$icons[$key])) {
            return '';
        }

        if (!empty(self::$registered[$key]) && class_exists('WP_Icons_Registry') && WP_Icons_Registry::get_instance()->is_registered(self::$icons[$key]['name'])) {
            return self::$icons[$key]['name'];
        }

        return self::$icons[$key]['fallback'];
    }

    /**
     * Supply the same SVGs as masks for older WordPress admin menus.
     *
     * If a file or inline styles are unavailable, the original Dashicon is
     * left visible instead. The SVGs are bundled, static plugin assets.
     *
     * @return string Inline CSS custom properties for the menu stylesheet.
     */
    public static function fallback_styles() {
        $properties = '';
        foreach (self::$icons as $key => $icon) {
            if (self::menu_icon($key) !== $icon['fallback']) {
                continue;
            }
            $svg = self::svg($key);
            if ($svg === '') {
                continue;
            }

            $colors = $key === 'suites'
                ? 'var(--bbe-icon-blue),var(--bbe-icon-gold)'
                : 'var(--bbe-icon-gold),var(--bbe-icon-blue)';
            $properties .= '--bbe-' . $key . '-mask:url("data:image/svg+xml;base64,' . base64_encode($svg) . '");';
            $properties .= '--bbe-' . $key . '-content:"";';
            $properties .= '--bbe-' . $key . '-paint:linear-gradient(135deg,' . $colors . ');';
        }

        return $properties === '' ? '' : '#adminmenu {' . $properties . '}';
    }

    /**
     * Read a known, bundled SVG file once per request.
     *
     * @param string $key Icon key.
     * @return string
     */
    private static function svg($key) {
        if (!array_key_exists($key, self::$svg)) {
            $file = BBE_PLUGIN_DIR . self::$icons[$key]['file'];
            $svg  = is_readable($file) ? file_get_contents($file) : false;
            self::$svg[$key] = is_string($svg) ? $svg : '';
        }

        return self::$svg[$key];
    }
}
