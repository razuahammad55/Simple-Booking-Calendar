<?php
/**
 * Autoload the isolated iCalendar parser bundled with Bluebird Booking.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

spl_autoload_register(static function ($class) {
    $prefixes = array(
        'BBE_Vendor\\Sabre\\VObject\\' => __DIR__ . '/vobject/lib/',
        'BBE_Vendor\\Sabre\\Xml\\'     => __DIR__ . '/xml/',
    );

    foreach ($prefixes as $prefix => $directory) {
        if (strpos($class, $prefix) !== 0) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        if (!preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative)) {
            return;
        }
        $file = $directory . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }
});
