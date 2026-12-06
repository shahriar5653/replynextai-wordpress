<?php

define('ABSPATH', __DIR__ . '/');

$stored_options = array();
$page_id = 7;
$mobile = false;

function get_option($key, $default = false) {
    global $stored_options;
    return 'replynextai_options' === $key ? $stored_options : $default;
}
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function is_admin() { return false; }
function is_feed() { return false; }
function is_robots() { return false; }
function is_trackback() { return false; }
function get_queried_object_id() { return $GLOBALS['page_id']; }
function wp_is_mobile() { return $GLOBALS['mobile']; }
function absint($value) { return abs((int) $value); }
function sanitize_textarea_field($value) { return trim((string) $value); }
function sanitize_text_field($value) { return trim((string) $value); }
function __($value) { return $value; }
function sanitize_hex_color($value) { return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : null; }
function esc_url_raw($value) { return (string) $value; }
function add_settings_error() {}
function update_option($key, $value) { $GLOBALS['stored_options'] = $value; return true; }

require_once __DIR__ . '/../includes/class-replynextai-plugin.php';

function check_display_rules($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$plugin = (new ReflectionClass('ReplyNextAI_Plugin'))->newInstanceWithoutConstructor();
$options_method = new ReflectionMethod('ReplyNextAI_Plugin', 'options');
$options_method->setAccessible(true);
$allowed_method = new ReflectionMethod('ReplyNextAI_Plugin', 'display_allowed');
$allowed_method->setAccessible(true);

// Existing installations with shared rules keep the same targeting for both modules.
$stored_options = array('show_on' => 'include', 'include_pages' => '7', 'exclude_pages' => '8', 'hide_mobile' => '1', 'hide_desktop' => '0');
$options = $options_method->invoke($plugin);
check_display_rules('include' === $options['ai_show_on'] && 'include' === $options['contact_show_on'], 'legacy shared targeting migrates in memory to both modules');
check_display_rules($allowed_method->invoke($plugin, 'ai') && $allowed_method->invoke($plugin, 'contact'), 'legacy included page remains visible to both modules');
$page_id = 8;
check_display_rules(!$allowed_method->invoke($plugin, 'ai') && !$allowed_method->invoke($plugin, 'contact'), 'legacy excluded page remains hidden for both modules');

// New rules are independent: each module can target a different page/device.
$stored_options = array_merge(ReplyNextAI_Plugin::defaults(), array(
    'ai_show_on' => 'include', 'ai_include_pages' => '9', 'ai_exclude_pages' => '', 'ai_hide_mobile' => '0', 'ai_hide_desktop' => '0',
    'contact_show_on' => 'include', 'contact_include_pages' => '10', 'contact_exclude_pages' => '', 'contact_hide_mobile' => '1', 'contact_hide_desktop' => '0',
));
$page_id = 9;
$mobile = false;
check_display_rules($allowed_method->invoke($plugin, 'ai'), 'AI chat can be enabled on its selected page');
check_display_rules(!$allowed_method->invoke($plugin, 'contact'), 'contact channels do not inherit the AI page selection');
$page_id = 10;
check_display_rules(!$allowed_method->invoke($plugin, 'ai') && $allowed_method->invoke($plugin, 'contact'), 'contact channels can use a different selected page');
$page_id = 9;
$mobile = true;
check_display_rules(!$allowed_method->invoke($plugin, 'contact') && $allowed_method->invoke($plugin, 'ai'), 'device visibility is independent between modules');

// Saving AI visibility does not overwrite Contact Channels rules.
$save_method = new ReflectionMethod('ReplyNextAI_Plugin', 'save_ai_display');
$save_method->setAccessible(true);
$result = $save_method->invoke($plugin, array('ai_enabled' => '1', 'ai_sitewide' => '1', 'ai_show_on' => 'include', 'ai_include_pages' => '11, 12', 'ai_hide_mobile' => '1'));
$options = $options_method->invoke($plugin);
check_display_rules('display_saved' === $result && '11,12' === $options['ai_include_pages'], 'AI rule save sanitizes selected page IDs');
check_display_rules('10' === $options['contact_include_pages'] && '1' === $options['contact_hide_mobile'], 'AI rule save preserves Contact Channels rules');

$sanitize_method = new ReflectionMethod('ReplyNextAI_Plugin', 'sanitize_options');
$sanitize_method->setAccessible(true);
$contact_form = array_merge($options, array('contact_show_on' => 'include', 'contact_include_pages' => '20, 21', 'contact_exclude_pages' => '22', 'contact_hide_mobile' => '0'));
$saved = $sanitize_method->invoke($plugin, $contact_form);
check_display_rules('20,21' === $saved['contact_include_pages'] && '22' === $saved['contact_exclude_pages'] && '0' === $saved['contact_hide_mobile'], 'Contact Channels settings sanitize and save independently');
check_display_rules('11,12' === $saved['ai_include_pages'] && '1' === $saved['ai_hide_mobile'], 'Contact Channels save preserves the AI display rules');

$styles = file_get_contents(__DIR__ . '/../assets/admin.css');
check_display_rules(false !== strpos($styles, '.rn-ai-page .rn-display-card,.rn-contact-page .rn-display-card'), 'both AI and Contact Channels receive the shared display-card layout');
check_display_rules(false !== strpos($styles, 'max-height: min(320px, 42vh); overflow-x: hidden; overflow-y: auto; overscroll-behavior: contain;'), 'page list has a viewport-bounded, independently scrollable region');

echo "PASS: independent AI and Contact Channels display rules, legacy compatibility and save isolation\n";
