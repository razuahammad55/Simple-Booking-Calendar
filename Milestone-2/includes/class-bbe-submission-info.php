<?php
/**
 * Privacy-conscious booking submission metadata.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Submission_Info {

    /**
     * Capture the server's peer address and a coarse user-agent summary.
     * Forwarded headers are deliberately not trusted unless a site's trusted
     * proxy integration supplies a verified address through the filter.
     */
    public static function capture() {
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? trim(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = apply_filters('bbe_booking_submission_ip', $ip);
        $agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
            ? substr(wp_unslash($_SERVER['HTTP_USER_AGENT']), 0, 1024) : '';
        return array(
            'ip' => self::valid_ip($ip),
            // Store only a coarse summary, not the full user-agent string.
            'device' => self::encode_device(self::parse_user_agent($agent)),
        );
    }

    /** Validate IPv4 or IPv6; never accept an address with a port or list. */
    public static function valid_ip($value) {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        return filter_var($value, FILTER_VALIDATE_IP) ? $value : '';
    }

    /** Best-effort classification; user-agent strings are client-supplied. */
    public static function parse_user_agent($agent) {
        if (!is_string($agent) || trim($agent) === '') {
            return array();
        }
        $agent = substr($agent, 0, 1024);
        $device = 'unknown';
        $os = '';
        if (preg_match('/Windows Phone/i', $agent)) {
            $device = 'mobile';
            $os = 'Windows Phone';
        } elseif (preg_match('/iPad/i', $agent) || (preg_match('/Macintosh/i', $agent) && preg_match('/Mobile/i', $agent))) {
            $device = 'tablet';
            $os = 'iPadOS';
        } elseif (preg_match('/iPhone|iPod/i', $agent)) {
            $device = 'mobile';
            $os = 'iOS';
        } elseif (preg_match('/Android/i', $agent)) {
            $device = preg_match('/Mobile/i', $agent) ? 'mobile' : 'tablet';
            $os = 'Android';
        } elseif (preg_match('/Kindle|Silk\/|PlayBook/i', $agent)) {
            $device = 'tablet';
        } elseif (preg_match('/Mobi|IEMobile|Opera Mini/i', $agent)) {
            $device = 'mobile';
        } elseif (preg_match('/Windows NT/i', $agent)) {
            $device = 'desktop';
            $os = 'Windows';
        } elseif (preg_match('/CrOS/i', $agent)) {
            $device = 'desktop';
            $os = 'ChromeOS';
        } elseif (preg_match('/Macintosh|Mac OS X/i', $agent)) {
            $device = 'desktop';
            $os = 'macOS';
        } elseif (preg_match('/Linux|X11/i', $agent)) {
            $device = 'desktop';
            $os = 'Linux';
        }

        // Match branded browsers before their shared Chromium/Safari tokens.
        $patterns = array(
            'Edge'            => '/(?:EdgA|EdgiOS|Edg)\/([0-9]+)/i',
            'Opera'           => '/(?:OPR|OPiOS|Opera Mini)\/([0-9]+)/i',
            'Samsung Internet' => '/SamsungBrowser\/([0-9]+)/i',
            'Firefox'         => '/(?:Firefox|FxiOS)\/([0-9]+)/i',
            'Chrome'          => '/(?:Chrome|CriOS)\/([0-9]+)/i',
            'Safari'          => '/Version\/([0-9]+).*Safari/i',
        );
        $browser = '';
        $version = '';
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $agent, $matches)) {
                $browser = $name;
                $version = $matches[1];
                break;
            }
        }
        if ($device === 'unknown' && $browser === '' && $os === '') {
            return array();
        }
        return array('device' => $device, 'browser' => $browser, 'version' => $version, 'os' => $os);
    }

    /** Validate the coarse summary before it is saved or displayed. */
    private static function normalize_device($data) {
        if (!is_array($data)) {
            return array();
        }
        $devices = array('desktop', 'mobile', 'tablet', 'unknown');
        $browsers = array('Edge', 'Opera', 'Samsung Internet', 'Firefox', 'Chrome', 'Safari');
        $systems = array('Windows Phone', 'iPadOS', 'iOS', 'Android', 'Windows', 'ChromeOS', 'macOS', 'Linux');
        $device = isset($data['device']) && in_array($data['device'], $devices, true) ? $data['device'] : 'unknown';
        $browser = isset($data['browser']) && in_array($data['browser'], $browsers, true) ? $data['browser'] : '';
        $version = isset($data['version']) && is_string($data['version']) && preg_match('/\A[0-9]{1,4}\z/', $data['version']) ? $data['version'] : '';
        $os = isset($data['os']) && in_array($data['os'], $systems, true) ? $data['os'] : '';
        if ($device === 'unknown' && $browser === '' && $os === '') {
            return array();
        }
        return array('device' => $device, 'browser' => $browser, 'version' => $browser ? $version : '', 'os' => $os);
    }

    /** Encode only recognized, bounded fields; no raw user agent is stored. */
    public static function encode_device($data) {
        $data = self::normalize_device($data);
        return $data ? wp_json_encode($data) : '';
    }

    /** Format the saved metadata for an administrator. */
    public static function display_device($value) {
        $data = is_string($value) ? self::normalize_device(json_decode($value, true)) : array();
        if (!$data) {
            return __('Unavailable', 'bluebird-booking');
        }
        $labels = array(
            'desktop' => __('Desktop', 'bluebird-booking'),
            'mobile'  => __('Mobile', 'bluebird-booking'),
            'tablet'  => __('Tablet', 'bluebird-booking'),
            'unknown' => __('Unknown device', 'bluebird-booking'),
        );
        $parts = array($labels[$data['device']]);
        if ($data['browser'] !== '') {
            $parts[] = $data['browser'] . ($data['version'] !== '' ? ' ' . $data['version'] : '');
        }
        if ($data['os'] !== '') {
            $parts[] = $data['os'];
        }
        return implode(' · ', $parts);
    }
}
