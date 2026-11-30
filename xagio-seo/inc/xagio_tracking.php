<?php
if (!defined('ABSPATH'))
    exit; // Exit if accessed directly

/**
 * "Track visitors with Xagio": an opt-in switch that adds Xagio's cookieless visitor script to the site's front end.
 *
 * Why it is shaped like this:
 * - OFF by default and never switched on for anybody: it is the site owner's choice (Xagio, 2026-11-23). Nothing is
 *   printed and nothing is asked of the Xagio server until an administrator turns it on in Settings > General.
 * - The public site key comes from the Xagio panel through the licence this site is connected with
 *   (POST /api/tracking_site_key: licence e-mail, licence key, this site's domain). The panel only hands out a key
 *   for a domain that is already the account's. The key is public anyway (it is in every page), it is stored as an
 *   option and checked against its format before it is ever printed.
 * - The script is enqueued like any other (async, no version query) with one data attribute, on the front end only:
 *   never in wp-admin, on the login page, in feeds, embeds, previews, the Customizer or AMP pages.
 * - The script host is the panel's sibling t.<domain> (app.xagio.net -> t.xagio.net), checked against a fixed list.
 */
if (!class_exists('XAGIO_TRACKING')) {

    class XAGIO_TRACKING
    {
        const OPT_ENABLED = 'XAGIO_TRACKING_ENABLED';
        const OPT_KEY     = 'XAGIO_TRACKING_SITE_KEY';
        const OPT_SCRIPT  = 'XAGIO_TRACKING_SCRIPT';
        const OPT_ACCOUNT = 'XAGIO_TRACKING_ACCOUNT';   // hash of the licence e-mail the key was handed out for
        const KEY_RE      = '/^[a-z0-9]{16}$/';
        const SCRIPT_RE   = '#^https://t\.xagio\.(net|com|dev)/x\.js$#';
        const HANDLE      = 'xagio-tracking';

        public static function initialize()
        {
            add_action('wp_enqueue_scripts', ['XAGIO_TRACKING', 'enqueue'], 20);
            add_filter('script_loader_tag', ['XAGIO_TRACKING', 'scriptTag'], 10, 2);
            add_action('admin_post_xagio_tracking_toggle', ['XAGIO_TRACKING', 'toggle']);
        }

        /**
         * The stored key and script, or null when the switch is off, the site is no longer connected to a Xagio account
         * (a disconnected site stops reporting to the account it left), or anything stored is not exactly as expected.
         */
        public static function active()
        {
            if (!defined('XAGIO_CONNECTED') || !XAGIO_CONNECTED) return null;
            if (!filter_var(get_option(self::OPT_ENABLED), FILTER_VALIDATE_BOOLEAN)) return null;
            $key    = (string) get_option(self::OPT_KEY, '');
            $script = (string) get_option(self::OPT_SCRIPT, '');
            if (!preg_match(self::KEY_RE, $key) || !preg_match(self::SCRIPT_RE, $script)) return null;
            // a key belongs to the account it was handed out for: reconnected to another account, the switch is off
            if (!hash_equals((string) get_option(self::OPT_ACCOUNT, ''), self::accountHash())) return null;
            return ['key' => $key, 'script' => $script];
        }

        public static function enqueue()
        {
            if (is_admin() || is_feed() || is_embed() || is_preview() || is_customize_preview() || is_robots() || is_trackback()) return;
            if ((function_exists('amp_is_request') && amp_is_request()) || (function_exists('is_amp_endpoint') && is_amp_endpoint())) return;
            $t = self::active();
            if ($t === null) return;
            // null version: no ?ver= on the URL; async where WordPress supports loading strategies (6.3+)
            wp_enqueue_script(self::HANDLE, $t['script'], [], null, ['strategy' => 'async', 'in_footer' => false]);
        }

        /** Adds the site key to our own script tag (and async on WordPress before 6.3). Every other tag is untouched. */
        public static function scriptTag($tag, $handle)
        {
            if ($handle !== self::HANDLE) return $tag;
            $t = self::active();
            if ($t === null) return '';
            $attrs = ' data-site="' . esc_attr($t['key']) . '"';
            if (strpos($tag, ' async') === false) $attrs .= ' async';
            return preg_replace('/<script\b/', '<script' . $attrs, $tag, 1);
        }

        /** Which account the site is connected with now (a hash of the licence e-mail; empty when not connected). */
        private static function accountHash()
        {
            $email = defined('XAGIO_LICENSE_EMAIL') ? (string) XAGIO_LICENSE_EMAIL : '';
            return $email === '' ? 'none' : hash('sha256', strtolower($email));
        }

        /** The script URL that belongs to the panel this plugin talks to: https://app.xagio.net -> https://t.xagio.net/x.js */
        public static function scriptUrl()
        {
            $host = strtolower((string) wp_parse_url(XAGIO_PANEL_URL, PHP_URL_HOST));
            $host = preg_replace('/^(app|www)\./', '', $host);
            $url  = 'https://t.' . $host . '/x.js';
            return preg_match(self::SCRIPT_RE, $url) ? $url : null;
        }

        /** Asks the panel for this site's public key through the connected licence. [key, null] or [null, message]. */
        public static function fetchKey()
        {
            if (!XAGIO_LICENSE::isLicenseSet($email, $licence)) {
                return [null, 'Connect this site to your Xagio account first, then switch tracking on.'];
            }
            if (!defined('XAGIO_DOMAIN') || XAGIO_DOMAIN === '') {
                return [null, 'This site\'s domain could not be read.'];
            }
            $r = wp_remote_post(XAGIO_PANEL_URL . '/api/tracking_site_key', [
                'timeout'     => 15,
                'redirection' => 0,
                'user-agent'  => 'Xagio - ' . XAGIO_CURRENT_VERSION . ' (' . XAGIO_DOMAIN . ')',
                'body'        => ['license_email' => $email, 'license_key' => $licence, 'domain' => XAGIO_DOMAIN],
            ]);
            if (is_wp_error($r)) {
                return [null, 'Xagio could not be reached. Please try again in a minute.'];
            }
            $code = (int) wp_remote_retrieve_response_code($r);
            $body = json_decode((string) wp_remote_retrieve_body($r), true);
            $key  = is_array($body) && isset($body['site_key']) ? (string) $body['site_key'] : '';
            if ($code === 200 && preg_match(self::KEY_RE, $key)) {
                return [$key, null];
            }
            $error = is_array($body) && isset($body['error']) ? (string) $body['error'] : '';
            if ($error === 'invalid_license') {
                return [null, 'Your Xagio licence was not accepted. Reconnect this site to your Xagio account.'];
            }
            if ($error === 'not_found') {
                return [null, 'Visitor tracking is not available for this site yet. Please try again later or contact Xagio support.'];
            }
            return [null, 'Xagio did not hand out a tracking key (HTTP ' . $code . '). Please try again later.'];
        }

        /** Settings > General: the switch. On: fetch and keep the key, then print from the next page view. Off: forget it. */
        public static function toggle()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');
            if (!current_user_can('manage_options')) {
                xagio_json('error', 'You are not allowed to change this setting.');
            }
            $on = isset($_POST['enabled']) && xagio_parse_bool(sanitize_text_field(wp_unslash($_POST['enabled'])));
            if (!$on) {
                delete_option(self::OPT_ENABLED);
                delete_option(self::OPT_KEY);
                delete_option(self::OPT_SCRIPT);
                delete_option(self::OPT_ACCOUNT);
                xagio_json('success', 'Visitor tracking is off. The Xagio script is no longer added to your pages.', ['enabled' => false]);
            }
            $script = self::scriptUrl();
            if ($script === null) {
                xagio_json('error', 'Visitor tracking is not available with this Xagio server.', ['enabled' => false]);
            }
            [$key, $message] = self::fetchKey();
            if ($key === null) {
                xagio_json('error', $message, ['enabled' => false]);
            }
            update_option(self::OPT_KEY, $key, true);
            update_option(self::OPT_SCRIPT, $script, true);
            update_option(self::OPT_ACCOUNT, self::accountHash(), true);
            update_option(self::OPT_ENABLED, true, true);
            xagio_json('success', 'Visitor tracking is on. Visits show in your Xagio account under this website\'s Visitors tab.', ['enabled' => true]);
        }
    }
}
