<?php
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-replynextai-cart-handoff.php';

function check($condition, $message) { if (!$condition) throw new LogicException($message); }
function home_url($path) { return 'https://store.example' . $path; }
function wp_parse_url($url) { return parse_url($url); }
function wc_get_checkout_url() { return 'https://store.example/checkout/'; }
function get_post($id) { return (object) array('post_type' => 'page', 'post_status' => 'publish'); }
function get_option($name) { return 23; }
function set_transient($key, $record, $ttl) { check($ttl === 600, 'TTL'); $GLOBALS['records'][$key] = $record; return true; }
function get_transient($key) { return $GLOBALS['records'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['records'][$key]); }
function add_query_arg($name, $value, $url) { return $url . '?' . $name . '=' . $value; }
function wp_next_scheduled(...$args) { return false; }
function wp_schedule_single_event(...$args) { return true; }
function add_option($key, ...$args) { return ($GLOBALS['scenario'] !== 'replay'); }
function nocache_headers() {}
function wp_die($message, $title, $args) { throw new RuntimeException($message, $args['response']); }
function wp_safe_redirect($url, $status) { check($url === wc_get_checkout_url() && $status === 303, 'assigned checkout'); echo 'redirect-ok'; }
function esc_url($value) { return $value; }
function esc_attr($value) { return $value; }
function apply_filters($hook, $value, ...$item) { check($hook === 'woocommerce_add_to_cart_validation' && $item === array(42, 2, 43, array('attribute_pa_size' => 'large')), 'validation receives exact item'); return $value; }
function WC() { return (object) array('cart' => new class {
    function is_empty() { return $GLOBALS['scenario'] !== 'nonempty'; }
    function add_to_cart(...$args) { check($args === array(42, 2, 43, array('attribute_pa_size' => 'large')), 'exact cart inputs'); $GLOBALS['additions']++; return 'key'; }
}); }
function wc_get_product($id) {
    if (!in_array($id, array(42, 43))) return false;
    return new class($id) {
        private $id;
        function __construct($id) { $this->id = $id; }
        function get_status() { return 'publish'; }
        function is_type($type) { return $type === ($this->id === 42 ? 'variable' : 'variation'); }
        function get_id() { return $this->id; }
        function get_parent_id() { return 42; }
        function is_purchasable() { return true; }
        function is_in_stock() { return true; }
        function has_enough_stock($qty) { return $qty <= 4 && $GLOBALS['scenario'] !== 'stock-changed'; }
        function is_sold_individually() { return false; }
        function get_variation_attributes() { return array('attribute_pa_size' => 'large'); }
    };
}
$scenario = $argv[1] ?? 'success';
$storedScenario = $scenario;
$scenario = 'mint';
$records = array();
$additions = 0;
$options = array('company_id' => 8, 'api_token' => 'test-only');
$payload = array('schemaVersion' => 2, 'companyId' => 8, 'line' => array('productId' => '42', 'variationId' => '43', 'quantity' => 2));
check(ReplyNextAI_Cart_Handoff::mint(array_replace($payload, array('schemaVersion' => 1)), $options) === null, 'unsupported protocol');
check(ReplyNextAI_Cart_Handoff::mint(array_replace($payload, array('line' => array_replace($payload['line'], array('quantity' => 5)))), $options) === null, 'insufficient stock');
$response = ReplyNextAI_Cart_Handoff::mint($payload, $options);
check(preg_match('~^https://store.example/\?replynext_cart=([a-f0-9]{64})$~D', $response['url'], $matches) === 1, 'opaque URL');
$scenario = $storedScenario;
$_SERVER['REQUEST_METHOD'] = $scenario === 'preview' ? 'GET' : 'POST';
$_SERVER['HTTP_ORIGIN'] = $scenario === 'foreign-origin' ? 'https://other.example' : 'https://store.example';
$_GET['replynext_cart'] = $_POST['replynext_cart'] = $matches[1];
if ($scenario === 'foreign-tenant') $options['company_id'] = 9;
if ($scenario === 'expired') $records = array();
register_shutdown_function(function () use (&$additions, $scenario) {
    check($additions === ($scenario === 'success' ? 1 : 0), 'unexpected cart mutation');
});
try { ReplyNextAI_Cart_Handoff::redeem($options); }
catch (RuntimeException $error) {
    $expected = array('foreign-tenant' => 410, 'foreign-origin' => 403, 'replay' => 409, 'nonempty' => 409, 'stock-changed' => 409, 'expired' => 410);
    check($error->getCode() === ($expected[$scenario] ?? -1), $error->getMessage());
    echo 'rejected-ok';
}
