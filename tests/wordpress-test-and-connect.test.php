<?php

define('ABSPATH', __DIR__ . '/');
define('REPLYNEXTAI_VERSION', '1.4.9');
require_once __DIR__ . '/../includes/class-replynextai-plugin.php';

$plugin = (new ReflectionClass('ReplyNextAI_Plugin'))->newInstanceWithoutConstructor();
$old_token = 'rnwp_live_' . str_repeat('a', 64);
$new_token = 'rnwp_live_' . str_repeat('b', 64);
$baseline = array_replace(ReplyNextAI_Plugin::defaults(), array(
    'api_token' => $old_token, 'company_id' => '4', 'whatsapp_label' => 'Existing contact label',
));
$stored = array(ReplyNextAI_Plugin::OPTION_KEY => $baseline, 'replynextai_widget_id' => 'legacy-widget');
$requests = array();
$writing = true;
$status = array(200, array('success' => true, 'company' => array('id' => 42)));
$widget = array(200, array('success' => true, 'widgetId' => 'verified-widget'));

function get_option($key, $default = false) { return $GLOBALS['stored'][$key] ?? $default; }
function add_option($key, $value) {
    if (isset($GLOBALS['stored'][$key])) return false;
    $GLOBALS['stored'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['stored'][$key]); }
function update_option($key, $data) {
    if ('throw' === $GLOBALS['writing']) throw new RuntimeException('storage unavailable');
    if (!$GLOBALS['writing']) return false;
    if (ReplyNextAI_Plugin::OPTION_KEY === $key) $data = $GLOBALS['plugin']->sanitize_options($data);
    if (get_option($key) === $data) return false;
    $GLOBALS['stored'][$key] = $data;
    return true;
}
function wp_parse_args($a, $b) { return array_replace($b, $a); }
function wp_parse_url($value) { return parse_url($value); }
function wp_http_validate_url($url) { return false !== filter_var($url, FILTER_VALIDATE_URL) && 'private.example' !== parse_url($url, PHP_URL_HOST); }
function untrailingslashit($value) { return rtrim($value, '/'); }
function esc_url_raw($value) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_textarea_field($value) { return sanitize_text_field($value); }
function sanitize_hex_color($value) { return preg_match('/^#[a-fA-F0-9]{6}$/', $value) ? $value : ''; }
function absint($value) { return abs((int) $value); }
function __($value) { return $value; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html__($value) { return esc_html($value); }
function esc_attr($value) { return esc_html($value); }
function esc_textarea($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function esc_html_e($value) { echo esc_html($value); }
function esc_attr_e($value) { echo esc_attr($value); }
function admin_url($path) { return 'https://store.example/wp-admin/' . $path; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="fixture-nonce" />'; }
function checked($a, $b) { if ($a === $b) echo ' checked="checked"'; }
function selected($a, $b) { if ((string) $a === (string) $b) echo ' selected="selected"'; }
function get_posts($args) { return array(); }
function submit_button($value) { echo '<input type="submit" value="' . esc_attr($value) . '" />'; }
function add_settings_error() {}
function settings_errors() {}
function settings_fields($group) { echo '<input type="hidden" name="option_page" value="' . esc_attr($group) . '" />'; }
function current_user_can($permission) { return 'manage_options' === $permission; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function wp_generate_uuid4() { return uniqid('lock-', true); }
function is_wp_error($value) { return $value instanceof RuntimeException; }
function wp_json_encode($value) { return json_encode($value); }
function home_url($path) { return 'https://store.example' . $path; }
function wp_safe_remote_get($url, $args) { $GLOBALS['requests'][] = array($url, $args); return $GLOBALS['status']; }
function wp_safe_remote_post($url, $args) {
    $GLOBALS['requests'][] = array($url, $args);
    return str_ends_with($url, '/checkout-readiness') ? ($GLOBALS['checkout_report'] ?? array(404, array())) : $GLOBALS['widget'];
}
function wp_remote_retrieve_response_code($response) { return $response[0]; }
function wp_remote_retrieve_body($response) { return wp_json_encode($response[1]); }
class WP_REST_Response {
    private $data;
    public function __construct($data, $status) { $this->data = $data; }
    public function get_data() { return $this->data; }
    public function header($key, $value) {}
}
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event($timestamp, $hook) {
    $GLOBALS['schedule_calls'] = ($GLOBALS['schedule_calls'] ?? 0) + 1;
    $GLOBALS['scheduled'][$hook] = $timestamp;
    return true;
}

function verify_connection($condition, $message) {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}

$connect = new ReflectionMethod('ReplyNextAI_Plugin', 'connect_ai');
$connect->setAccessible(true);
$display = new ReflectionMethod('ReplyNextAI_Plugin', 'save_ai_display');
$display->setAccessible(true);
$widget_id = new ReflectionMethod('ReplyNextAI_Plugin', 'saved_widget_id');
$widget_id->setAccessible(true);
$input = array('server_url' => 'https://new.example/', 'api_token' => $new_token, 'ai_enabled' => '1', 'ai_sitewide' => '1', 'company_id' => '999');
$key = ReplyNextAI_Plugin::OPTION_KEY;
verify_connection('legacy-widget' === $widget_id->invoke($plugin, $baseline), 'upgrade keeps the legacy widget');

$safe_status = $status;
$safe_widget = $widget;
foreach (array(
    array('rejected', array(401, array()), $safe_widget, 1),
    array('rate_limited', array(429, array()), $safe_widget, 1),
    array('unreachable', new RuntimeException('request timed out'), $safe_widget, 1),
    array('unexpected_response', array(302, array()), $safe_widget, 1),
    array('unexpected_response', array(200, array('success' => true, 'company' => array('id' => -3))), $safe_widget, 1),
    array('widget_origin', $safe_status, array(409, array('code' => 'WORDPRESS_SITE_ORIGIN_CONFLICT')), 2),
    array('widget_revoked', $safe_status, array(409, array('code' => 'WORDPRESS_WIDGET_REVOKED')), 2),
    array('widget_error', $safe_status, array(200, array('success' => true)), 2),
) as $case) {
    list($expected, $status, $widget, $count) = $case;
    $requests = array();
    verify_connection($expected === $connect->invoke($plugin, $input), "specific notice for $expected");
    verify_connection($count === count($requests), 'failed authentication never provisions a widget');
    verify_connection($baseline === $stored[$key] && 'legacy-widget' === $stored['replynextai_widget_id'], 'failure retains the entire old connection and widget');
    verify_connection(!isset($stored[ReplyNextAI_Plugin::PROVISION_LOCK_OPTION]), 'lock released after failure');
}

$status = $safe_status;
$widget = $safe_widget;
$requests = array();
verify_connection('invalid_token' === $connect->invoke($plugin, array('server_url' => 'https://new.example', 'api_token' => '')), 'blank input cannot send old token to a different origin');
foreach (array('http://new.example', 'https://private.example', 'https://new.example?redirect=example.org', array('https://new.example')) as $invalid_url) {
    verify_connection('invalid_url' === $connect->invoke($plugin, array_replace($input, array('server_url' => $invalid_url))), 'invalid endpoint is rejected locally');
}
verify_connection(array() === $requests, 'invalid input performs no remote request');

foreach (array(false, 'throw') as $writing) {
    verify_connection('company_save_error' === $connect->invoke($plugin, $input), 'storage failure is not reported as successful');
    verify_connection($baseline === $stored[$key] && 'legacy-widget' === $widget_id->invoke($plugin, $stored[$key]), 'failed single write does not replace the old binding');
}

$writing = true;
$requests = array();
verify_connection('success' === $connect->invoke($plugin, $input), 'new input is verified and saved on first click');
verify_connection(array('https://new.example/api/wordpress/status', 'https://new.example/api/wordpress/widget') === array_column($requests, 0), 'both calls use the submitted endpoint');
foreach ($requests as $request) {
    verify_connection('Bearer ' . $new_token === $request[1]['headers']['Authorization'] && 0 === $request[1]['redirection'], 'only submitted token is used, with no redirects');
}
verify_connection(array('siteUrl' => 'https://store.example/') === json_decode($requests[1][1]['body'], true), 'widget is provisioned for the actual WordPress site');
verify_connection('42' === $stored[$key]['company_id'] && $new_token === $stored[$key]['api_token'] && 'verified-widget' === $widget_id->invoke($plugin, $stored[$key]), 'server-authorized company and widget are committed with the new token');
verify_connection('0' === $stored[$key]['ai_enabled'] && '0' === $stored[$key]['ai_sitewide'] && 'Existing contact label' === $stored[$key]['whatsapp_label'], 'connection cannot silently enable display or reset other settings');
verify_connection('success' === $connect->invoke($plugin, array('server_url' => 'https://new.example', 'api_token' => '')), 'blank password retests the same saved server and handles an unchanged write');

verify_connection('display_saved' === $display->invoke($plugin, array('ai_enabled' => '1', 'ai_sitewide' => '1', 'api_token' => $old_token)), 'display choices save separately');
verify_connection($new_token === $stored[$key]['api_token'] && '1' === $stored[$key]['ai_enabled'] && '1' === $stored[$key]['ai_sitewide'], 'display form cannot replace verified credentials');

$checkout_report = array(200, array('success' => true, 'readiness' => array(
    'version' => 1, 'status' => 'needs_attention', 'title' => 'Needs attention',
    'message' => 'WooCommerce is not active on this site.', 'nextStep' => 'Activate WooCommerce and recheck.',
)));
$requests = array();
ob_start();
$plugin->ai_page();
$markup = ob_get_clean();
$page = new DOMDocument();
$page->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($page);
$connection = '//form[input[@name="action" and @value="replynextai_test_connection"]]';
$display_form = '//form[@id="rn-ai-display-form"]';
verify_connection(1 === $xpath->query($connection . '//input[@name="replynextai_options[server_url]"]')->length &&
    1 === $xpath->query($connection . '//input[@id="rn-ai-token" and not(@value)]')->length &&
    1 === $xpath->query($connection . '//button[@type="submit" and normalize-space(.)="Test & Connect"]')->length,
    'rendered button submits URL and draft password together without pre-filling the saved secret');
verify_connection(1 === $xpath->query($display_form . '/input[@name="action" and @value="replynextai_save_ai_display"]')->length &&
    3 === $xpath->query('//input[@type="checkbox" and @form="rn-ai-display-form"]')->length &&
    0 === $xpath->query($display_form . '//input[@type="password"]')->length,
    'rendered display form owns only its toggles and sends no token');
verify_connection(false !== strpos($markup, 'name="replynextai_options[ai_show_on]"') &&
    false !== strpos($markup, 'name="replynextai_options[ai_hide_mobile]"'),
    'AI-only page and device visibility controls are on the AI settings page');
verify_connection(false !== strpos($markup, 'rn-connection-indicator') && false !== strpos($markup, 'Connected') && false !== strpos($markup, 'AI chat enabled'),
    'AI settings show the saved connection and AI enabled state clearly');
verify_connection(false === strpos($markup, $new_token) && false === strpos($markup, $old_token), 'known tokens never appear in rendered settings');
verify_connection(str_contains($markup, 'Chat checkout readiness') && str_contains($markup, 'Activate WooCommerce and recheck.'), 'connection page shows the shared readiness result');
verify_connection(1 === $xpath->query('//form[input[@name="action" and @value="replynextai_recheck_checkout"]]/input[@name="_wpnonce"]')->length, 'recheck has its own nonce-protected form');
verify_connection(1 === count($requests) && 'https://new.example/api/wordpress/checkout-readiness' === $requests[0][0], 'viewing checkout readiness only calls the diagnostic endpoint');
$diagnostic = json_decode($requests[0][1]['body'], true);
verify_connection('https://store.example/' === $diagnostic['siteUrl'] && 'woocommerce_inactive' === $diagnostic['requirements']['reason'] && false === strpos($requests[0][1]['body'], $new_token), 'diagnostic contains only local store capability, with credentials confined to the Authorization header');
ob_start();
$plugin->ai_page();
ob_end_clean();
verify_connection(1 === count($requests), 'reloading settings reuses the short-lived diagnostic for this connection');

ob_start();
$plugin->whatsapp_page();
$contact_markup = ob_get_clean();
$contact_page = new DOMDocument();
$contact_page->loadHTML($contact_markup, LIBXML_NOERROR | LIBXML_NOWARNING);
$contact_xpath = new DOMXPath($contact_page);
verify_connection(1 === $contact_xpath->query('//select[@name="replynextai_options[contact_show_on]"]')->length &&
    2 === $contact_xpath->query('//input[@name="replynextai_options[contact_hide_mobile]"]')->length,
    'Contact Channels page exposes its own page and device visibility controls');
verify_connection(0 === $contact_xpath->query('//select[@name="replynextai_options[ai_show_on]"]')->length &&
    false !== strpos($contact_markup, 'name="replynextai_options[ai_show_on]"'),
    'Contact Channels page keeps AI display settings separate and preserved');

if (!class_exists('WooCommerce')) { class WooCommerce {} }
$stored[$key] = ReplyNextAI_Plugin::defaults();
verify_connection('success' === $connect->invoke($plugin, $input), 'first WooCommerce connection remains successful');
verify_connection(1 === $schedule_calls && isset($scheduled['replynextai_deferred_product_sync']), 'first successful WooCommerce connection queues the existing background catalog job');
verify_connection('success' === $connect->invoke($plugin, $input) && 1 === $schedule_calls, 'retesting an existing connection does not queue another catalog import');

echo "PASS: Test & Connect validates unsaved input, preserves working credentials on failure, and saves display separately\n";
