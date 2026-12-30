<?php
if (!defined('ABSPATH')) exit;

/**
 * evive #882: read and set the evive Cookie Banner settings (plugin evive-cookie-banner, option `evive_cookie_banner`).
 *
 * GET  /evive/v1/cookie-banner  installed/active/version of the banner plugin and its settings
 *                               (mode, gtm_id, privacy_url, language, revision; a key not stored gets the banner's
 *                               default and is listed in defaults_used).
 * POST /evive/v1/cookie-banner  {gtm_id?, privacy_url?} (null = remove the key): writes only those keys into the option of the site of the
 *                               request (Multisite: get_option/update_option are per site), keeps every other key,
 *                               returns the old values so evive can undo, and purges the page caches (the banner's
 *                               config is printed on every page). Mode stays read-only here (not part of #882's Goal).
 *
 * Errors write nothing: 400 for an invalid value, 409 when the banner plugin is missing or inactive, or when the option
 * holds something other than an array.
 */
class Evive_Cookie_Banner {

    const PLUGIN = 'evive-cookie-banner/evive-cookie-banner.php';
    const OPTION = 'evive_cookie_banner';
    const KEYS   = ['mode', 'gtm_id', 'privacy_url', 'language', 'revision'];
    // What evive-cookie-banner 1.2.0 uses for a key the option doesn't have (seen in its eviveCookieBannerConfig on a
    // fresh site, 30 Dec 2026). GET reports these as the value and names them in "defaults_used".
    const DEFAULTS = ['mode' => 'preview', 'gtm_id' => '', 'privacy_url' => '', 'language' => 'site', 'revision' => 1];

    public function register_routes() {
        register_rest_route('evive/v1', '/cookie-banner', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'get_settings'],
                'permission_callback' => 'evive_can_manage_site',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'set_settings'],
                'permission_callback' => 'evive_can_manage_site',
            ],
        ]);
    }

    /** installed / active / version of the banner plugin on this site (network-activated counts as active). */
    public static function plugin_status(): array {
        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins   = get_plugins();
        $installed = isset($plugins[self::PLUGIN]);
        return [
            'installed' => $installed,
            'active'    => $installed && is_plugin_active(self::PLUGIN),
            'version'   => $installed ? ($plugins[self::PLUGIN]['Version'] ?? null) : null,
        ];
    }

    /** The settings evive works with; a key the option doesn't have gets the banner's default. */
    private static function pick(array $opt): array {
        $out = [];
        foreach (self::KEYS as $k) $out[$k] = array_key_exists($k, $opt) ? $opt[$k] : self::DEFAULTS[$k];
        return $out;
    }

    private static function defaults_used(array $opt): array {
        return array_values(array_filter(self::KEYS, function ($k) use ($opt) { return !array_key_exists($k, $opt); }));
    }

    public function get_settings(WP_REST_Request $request) {
        $status = self::plugin_status();
        $raw    = get_option(self::OPTION, null);
        return rest_ensure_response(array_merge($status, [
            'blog_id'       => get_current_blog_id(),
            'stored'        => is_array($raw),
            'settings'      => self::pick(is_array($raw) ? $raw : []),
            'defaults_used' => self::defaults_used(is_array($raw) ? $raw : []),
        ]));
    }

    public function set_settings(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) $body = $request->get_body_params() ?: [];

        // Validate everything first: nothing is written unless every given field is valid.
        $new = [];
        if (array_key_exists('gtm_id', $body)) {
            // null removes the key again (undo when "old" was null), '' empties it; otherwise GTM-XXXX, 4-10 capitals/digits.
            $gtm = $body['gtm_id'] === null ? null : (is_string($body['gtm_id']) ? trim($body['gtm_id']) : false);
            if ($gtm === false || (is_string($gtm) && $gtm !== '' && !preg_match('/^GTM-[A-Z0-9]{4,10}$/', $gtm))) {
                return new WP_Error('evive_invalid_gtm_id',
                    'gtm_id must look like GTM-XXXXXXX (GTM- followed by 4 to 10 capital letters or digits), or be empty or null to remove it.',
                    ['status' => 400]);
            }
            $new['gtm_id'] = $gtm;
        }
        if (array_key_exists('privacy_url', $body)) {
            $url = $body['privacy_url'] === null ? null : (is_string($body['privacy_url']) ? trim($body['privacy_url']) : false);
            if ($url === false || (is_string($url) && $url !== '' && (!preg_match('#^https?://#i', $url) || !wp_http_validate_url($url)))) {
                return new WP_Error('evive_invalid_privacy_url',
                    'privacy_url must be a full http(s) URL, or be empty or null to remove it.',
                    ['status' => 400]);
            }
            $new['privacy_url'] = ($url === null || $url === '') ? $url : esc_url_raw($url);
        }
        if (!$new) {
            return new WP_Error('evive_no_fields',
                'Nothing to change. Send gtm_id and/or privacy_url (mode, language and revision are read-only here).',
                ['status' => 400]);
        }

        $status = self::plugin_status();
        if (!$status['active']) {
            return new WP_Error('evive_cookie_banner_missing',
                $status['installed']
                    ? 'The evive Cookie Banner plugin is installed but not active on this site. Activate it first; nothing was changed.'
                    : 'The evive Cookie Banner plugin is not installed on this site. Install and activate it first; nothing was changed.',
                ['status' => 409] + $status);
        }

        $raw = get_option(self::OPTION, null);
        if ($raw !== null && $raw !== false && !is_array($raw)) {
            return new WP_Error('evive_cookie_banner_option',
                'The Cookie Banner option on this site is not in the expected format; nothing was changed.',
                ['status' => 409]);
        }
        $opt = is_array($raw) ? $raw : [];

        $old = [];
        foreach ($new as $k => $v) $old[$k] = array_key_exists($k, $opt) ? $opt[$k] : null;

        $changed = false;
        foreach ($new as $k => $v) {
            if ($v === null) {                       // remove the key (undo to "not set")
                if (array_key_exists($k, $opt)) { unset($opt[$k]); $changed = true; }
                continue;
            }
            if (!array_key_exists($k, $opt) || $opt[$k] !== $v) $changed = true;
            $opt[$k] = $v;
        }
        $cache = null;
        if ($changed) {
            update_option(self::OPTION, $opt);
            // The banner config is printed on every page: a site-wide purge, as for kit settings (evive #88).
            $cache = evive_purge_all_caches();
        }

        return rest_ensure_response([
            'success'  => true,
            'changed'  => $changed,
            'blog_id'  => get_current_blog_id(),
            'old'      => $old,
            'new'      => $new,
            'settings'      => self::pick($opt),
            'defaults_used' => self::defaults_used($opt),
            'cache'         => $cache,
        ]);
    }
}
