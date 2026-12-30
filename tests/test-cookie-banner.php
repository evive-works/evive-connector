<?php
/**
 * evive #882: tests for Evive_Cookie_Banner (GET/POST /evive/v1/cookie-banner) with minimal WordPress stubs.
 * Run: php tests/test-cookie-banner.php   (exit 0 = all passed). CLI only; no WordPress needed.
 */
if (PHP_SAPI !== 'cli') exit;

define('ABSPATH', __DIR__ . '/');

// ── WordPress stubs ───────────────────────────────────────────────────────
$GLOBALS['t_options'] = [];
$GLOBALS['t_plugins'] = [];      // plugin file => header array
$GLOBALS['t_active']  = [];      // active plugin files
$GLOBALS['t_actions'] = [];
$GLOBALS['t_blog']    = 1;

class WP_Error {
    public $code, $message, $data;
    function __construct($code = '', $message = '', $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
}
class WP_REST_Request {
    private $json;
    function __construct($json = null) { $this->json = $json; }
    function get_json_params() { return $this->json; }
    function get_body_params() { return []; }
}
function rest_ensure_response($x) { return $x; }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['t_options'][$GLOBALS['t_blog']] ?? []) ? $GLOBALS['t_options'][$GLOBALS['t_blog']][$k] : $d; }
function update_option($k, $v) { $GLOBALS['t_options'][$GLOBALS['t_blog']][$k] = $v; return true; }
function get_current_blog_id() { return $GLOBALS['t_blog']; }
function get_plugins() { return $GLOBALS['t_plugins']; }
function is_plugin_active($p) { return in_array($p, $GLOBALS['t_active'], true); }
function wp_http_validate_url($u) { return filter_var($u, FILTER_VALIDATE_URL) ? $u : false; }
function esc_url_raw($u) { return $u; }
function do_action($a, ...$args) { $GLOBALS['t_actions'][] = $a; }
function evive_purge_all_caches(): array { do_action('litespeed_purge_all', 'evive full cache clear'); return ['elementor_files_manager_clear_cache_called' => false]; }

require __DIR__ . '/../includes/class-cookie-banner.php';

// ── helpers ───────────────────────────────────────────────────────────────
$fails = 0; $count = 0;
function check($name, $cond) { global $fails, $count; $count++; if (!$cond) { $fails++; echo "FAIL $name\n"; } else { echo "ok   $name\n"; } }
function reset_site($opt = null, $installed = true, $active = true) {
    $GLOBALS['t_options'] = [1 => [], 2 => []];
    if ($opt !== null) $GLOBALS['t_options'][1]['evive_cookie_banner'] = $opt;
    $GLOBALS['t_plugins'] = $installed ? [Evive_Cookie_Banner::PLUGIN => ['Version' => '1.2.0']] : [];
    $GLOBALS['t_active']  = $active ? [Evive_Cookie_Banner::PLUGIN] : [];
    $GLOBALS['t_actions'] = [];
    $GLOBALS['t_blog']    = 1;
}
$cb = new Evive_Cookie_Banner();
$base = ['mode' => 'live', 'language' => 'site', 'gtm_id' => '', 'privacy_url' => 'https://example.nl/privacy/', 'revision' => 3, 'media' => true];

// GET
reset_site($base);
$r = $cb->get_settings(new WP_REST_Request());
check('GET installed/active/version', $r['installed'] === true && $r['active'] === true && $r['version'] === '1.2.0');
check('GET settings', $r['settings'] === ['mode' => 'live', 'gtm_id' => '', 'privacy_url' => 'https://example.nl/privacy/', 'language' => 'site', 'revision' => 3] && $r['stored'] === true && $r['defaults_used'] === []);
reset_site(null, false, false);
$r = $cb->get_settings(new WP_REST_Request());
check('GET without plugin', $r['installed'] === false && $r['active'] === false && $r['version'] === null && $r['stored'] === false);
check('GET without option: banner defaults', $r['settings'] === ['mode' => 'preview', 'gtm_id' => '', 'privacy_url' => '', 'language' => 'site', 'revision' => 1] && count($r['defaults_used']) === 5);
reset_site(['gtm_id' => 'GTM-ABCD']);
$r = $cb->get_settings(new WP_REST_Request());
check('GET partial option: stored key + defaults', $r['settings']['gtm_id'] === 'GTM-ABCD' && $r['settings']['mode'] === 'preview' && $r['defaults_used'] === ['mode', 'privacy_url', 'language', 'revision']);

// POST valid gtm_id
reset_site($base);
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
$o = get_option('evive_cookie_banner');
check('POST stores gtm_id', $o['gtm_id'] === 'GTM-ABC1234');
check('POST keeps other keys', $o['mode'] === 'live' && $o['revision'] === 3 && $o['media'] === true && $o['privacy_url'] === 'https://example.nl/privacy/');
check('POST returns old value', $r['old'] === ['gtm_id' => ''] && $r['new'] === ['gtm_id' => 'GTM-ABC1234'] && $r['changed'] === true);
check('POST purges caches', in_array('litespeed_purge_all', $GLOBALS['t_actions'], true));

// same value again: no write, no purge
$GLOBALS['t_actions'] = [];
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
check('POST same value: unchanged, no purge', $r['changed'] === false && !$GLOBALS['t_actions']);

// invalid IDs: 400, nothing changes
foreach (['GTM-abc1234', 'GTM-ABC', 'GTM-ABCDEFGHIJK', 'UA-12345', 'G-ABC1234', ' GTM-AB CD ', 123, ['GTM-ABCD']] as $bad) {
    reset_site($base);
    $r = $cb->set_settings(new WP_REST_Request(['gtm_id' => $bad]));
    check('POST invalid ' . json_encode($bad) . ' -> 400, unchanged',
        $r instanceof WP_Error && $r->data['status'] === 400 && get_option('evive_cookie_banner') === $base && !$GLOBALS['t_actions']);
}
// edges of the pattern
foreach (['GTM-ABCD', 'GTM-ABCDEFGHIJ', ' GTM-K9X2Q7M '] as $good) {
    reset_site($base);
    $r = $cb->set_settings(new WP_REST_Request(['gtm_id' => $good]));
    check('POST valid ' . json_encode($good), is_array($r) && get_option('evive_cookie_banner')['gtm_id'] === trim($good));
}
// invalid privacy_url together with a valid gtm_id: nothing written
reset_site($base);
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234', 'privacy_url' => 'javascript:alert(1)']));
check('POST bad privacy_url -> 400, gtm_id not written either', $r instanceof WP_Error && $r->data['status'] === 400 && get_option('evive_cookie_banner') === $base);
// no fields
reset_site($base);
$r = $cb->set_settings(new WP_REST_Request(['mode' => 'off']));
check('POST without gtm_id/privacy_url -> 400', $r instanceof WP_Error && $r->data['status'] === 400 && get_option('evive_cookie_banner') === $base);

// plugin missing / inactive: 409, no option written
reset_site(null, false, false);
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
check('POST plugin missing -> 409, no option', $r instanceof WP_Error && $r->data['status'] === 409 && get_option('evive_cookie_banner', 'none') === 'none' && str_contains($r->message, 'not installed'));
reset_site($base, true, false);
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
check('POST plugin inactive -> 409, unchanged', $r instanceof WP_Error && $r->data['status'] === 409 && get_option('evive_cookie_banner') === $base && str_contains($r->message, 'not active'));

// option not stored yet: created with only the given key
reset_site(null);
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
check('POST without stored option creates it', get_option('evive_cookie_banner') === ['gtm_id' => 'GTM-ABC1234'] && $r['old'] === ['gtm_id' => null]);
// undo with old = null removes the key again
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => null]));
check('POST gtm_id null removes the key (undo)', get_option('evive_cookie_banner') === [] && $r['changed'] === true);

// option in an unexpected format: 409, untouched
reset_site('garbage');
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-ABC1234']));
check('POST non-array option -> 409, untouched', $r instanceof WP_Error && $r->data['status'] === 409 && get_option('evive_cookie_banner') === 'garbage');

// Multisite: only the site of the request
reset_site($base);
$GLOBALS['t_options'][2]['evive_cookie_banner'] = $base;
$GLOBALS['t_blog'] = 2;
$r = $cb->set_settings(new WP_REST_Request(['gtm_id' => 'GTM-SITE2XX']));
check('Multisite: writes only the request\'s site', $GLOBALS['t_options'][2]['evive_cookie_banner']['gtm_id'] === 'GTM-SITE2XX' && $GLOBALS['t_options'][1]['evive_cookie_banner'] === $base && $r['blog_id'] === 2);

echo "\n" . ($count - $fails) . "/$count passed\n";
exit($fails ? 1 : 0);
