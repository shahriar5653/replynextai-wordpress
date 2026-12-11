<?php
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-replynextai-block-checkout.php';
function check_block($value, $label) { if (!$value) throw new LogicException($label); }
if (($argv[1] ?? '') === 'disable-cod') {
    define('REPLYNEXTAI_BLOCK_COD', false);
    check_block(!ReplyNextAI_Block_Checkout::enabled() && ReplyNextAI_Block_Fields::enabled(), 'COD can be disabled independently');
    exit;
}
if (($argv[1] ?? '') === 'disable-fields') {
    define('REPLYNEXTAI_BLOCK_DYNAMIC_FIELDS', false);
    check_block(ReplyNextAI_Block_Checkout::enabled() && !ReplyNextAI_Block_Fields::enabled(), 'dynamic fields can be disabled independently');
    exit;
}
function add_query_arg($name, $value, $url) { return $url . '?' . http_build_query(array($name => $value)); }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_header($response, $name) { return 'fixture.cart.token.not-a-secret'; }
function wp_remote_retrieve_body($response) { return json_encode($response); }
function sanitize_text_field($value) { return $value; }
function get_woocommerce_currency() { return 'BDT'; }
function wc_format_decimal($number, $places) { return number_format((float) $number, $places, '.', ''); }
function get_option($key, $default = false) { return $GLOBALS['records'][$key] ?? $default; }
function update_option($key, $value, $autoload) { $GLOBALS['records'][$key] = $value; return true; }
function wp_cache_delete(...$args) {}
function maybe_serialize($value) { return serialize($value); }
function wc_get_order($id) { return $id === 100 ? $GLOBALS['order'] : null; }
class ReplyNextAI_Checkout {
    public static function block_terms_acceptance_matches($record) { return empty($record['termsAcceptance']); }
}
$records = array();
$wpdb = new class {
    public $options = 'wp_options';
    function prepare($sql, $key, $record) { return array($key, $record); }
    function query($prepared) {
        if (isset($GLOBALS['records'][$prepared[0]])) return 0;
        $GLOBALS['records'][$prepared[0]] = unserialize($prepared[1]);
        return 1;
    }
};
$order = new class {
    public $meta = array();
    public $status = 'checkout-draft';
    public $createdVia = 'store-api';
    function get_id() { return 100; }
    function get_customer_id() { return 0; }
    function get_currency() { return 'BDT'; }
    function get_total() { return '270'; }
    function get_shipping_total() { return '50'; }
    function get_total_tax() { return '20'; }
    function get_payment_method() { return 'cod'; }
    function get_status() { return $this->status; }
    function has_status($statuses) { return in_array($this->status, (array) $statuses, true); }
    function get_order_number() { return '100'; }
    function get_meta($key) { return $this->meta[$key] ?? ''; }
    function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    function save_meta_data() {}
    function save() {}
    function set_created_via($via) { $this->createdVia = $via; }
    function get_items($type = 'line_item') {
        return $type === 'shipping' ? array(new class {
            function get_method_id() { return 'flat_rate'; }
            function get_instance_id() { return 7; }
        }) : array(new class {
            function get_product_id() { return 42; }
            function get_variation_id() { return 43; }
            function get_quantity() { return 2; }
            function get_total() { return '200'; }
        });
    }
};
function wc_get_product($id) {
    return new class($id) {
        private $id;
        function __construct($id) { $this->id = $id; }
        function get_id() { return $this->id; }
        function get_status() { return 'publish'; }
        function is_type($type) { return $type === ($this->id === 43 ? 'variation' : 'variable'); }
        function get_parent_id() { return 42; }
        function get_variation_attributes() { return array('attribute_pa_size' => 'large'); }
    };
}
function wp_safe_remote_request($url, $args) {
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    $route = $query['rest_route'];
    check_block(parse_url($url, PHP_URL_HOST) === 'store.example', 'transport origin');
    check_block($args['redirection'] === 0 && !isset($args['headers']['Cookie']), 'isolated transport');
    $GLOBALS['calls'][] = $route;
    if ($route === '/wc/store/v1/cart') {
        check_block(!isset($args['headers']['Cart-Token']), 'starts with a fresh session');
        return array('items' => array());
    }
    check_block($args['headers']['Cart-Token'] === 'fixture.cart.token.not-a-secret', 'same isolated token');
    $body = isset($args['body']) ? json_decode($args['body'], true) : null;
    if ($route === '/wc/store/v1/cart/add-item') check_block($body === array('id' => 43, 'quantity' => 2), 'exact variation and quantity');
    if ($route === '/wc/store/v1/cart/update-customer') check_block($body['billing_address']['country'] === 'BD' && !isset($body['shipping_address']['email']), 'checkout addresses');
    if ($route === '/wc/store/v1/checkout' && $args['method'] === 'POST') {
        check_block($body['payment_method'] === 'cod' && $body['expected_total'] === '27000' && false === $body['create_account'], 'native COD POST');
        if (!empty($GLOBALS['custom_case'])) {
            check_block($body['billing_address']['city'] === 'Dhaka' && $body['shipping_address']['city'] === 'Sylhet', 'separate destinations');
            check_block($body['additional_fields'] === array('fixture/gift' => true, 'fixture/door' => 'front'), 'native namespaced fields and boolean conversion');
            check_block($body['shipping_address']['fixture/unit'] === 'A5', 'native address field');
        }
        if ($GLOBALS['simulate_lost_response']) {
            $native_request = new class($args['headers']) {
                private $headers;
                function __construct($headers) { $this->headers = array_change_key_case($headers); }
                function get_header($key) { return $this->headers[$key] ?? ''; }
                function get_method() { return 'POST'; }
                function get_route() { return '/wc/store/v1/checkout'; }
            };
            ReplyNextAI_Block_Checkout::bind_native_draft($GLOBALS['order'], $native_request);
            ReplyNextAI_Block_Checkout::guard_native_confirmation($GLOBALS['order']);
            $GLOBALS['order']->status = 'processing';
            throw new RuntimeException('response lost after native processing');
        }
        return array('order_id' => 100);
    }
    if ($route === '/wc/store/v1/checkout') return array('order_id' => 100, 'status' => 'checkout-draft');
    $rate = array('rate_id' => 'flat_rate:7', 'method_id' => 'flat_rate', 'currency_minor_unit' => 2, 'price' => '5000', 'currency_code' => 'BDT', 'name' => 'Local', 'selected' => $route === '/wc/store/v1/cart/select-shipping-rate');
    return array('items' => array(array('id' => 43, 'quantity' => 2, 'name' => 'Large', 'totals' => array('line_total' => '20000'))),
        'totals' => array('currency_code' => 'BDT', 'currency_minor_unit' => 2, 'total_items' => '20000', 'total_shipping' => '5000', 'total_tax' => '2000', 'total_price' => '27000'),
        'needs_shipping' => true, 'shipping_rates' => array(array('package_id' => 0, 'shipping_rates' => array($rate))), 'payment_methods' => array('cod'));
}
$calls = array();
$simulate_lost_response = false;
check_block(ReplyNextAI_Block_Checkout::enabled() && ReplyNextAI_Block_Fields::enabled(), 'both enabled by default');
$adapter = new ReplyNextAI_Block_Checkout('https://store.example');
$quote = $adapter->evaluate(array('lines' => array(array('productId' => '42', 'variationId' => '43', 'quantity' => 2)),
    'customer' => array('billing_country' => 'BD', 'billing_email' => 'example@example.test'), 'shippingRateId' => 'flat_rate:7',
    'paymentMethod' => 'cod'), array(array('id' => 'billing_country', 'required' => true), array('id' => 'billing_email', 'required' => true)), false);
check_block($quote['total'] === '270.00' && $quote['shipping'] === '50.00' && $quote['tax'] === '20.00' && $quote['checkoutAdapter'] === 'block-cod-v1', 'normalized native quote');
check_block(!in_array('/wc/store/v1/checkout', $calls, true), 'quote never touches native checkout');
check_block($adapter->submit($quote)['order_id'] === 100, 'native checkout response');
$calls = array();
$simulate_lost_response = true;
$payload = array('companyId' => 12, 'siteUrl' => 'https://store.example', 'confirmed' => true,
    'idempotencyKey' => str_repeat('a', 64), 'expectedQuote' => $quote,
    'lines' => array(array('productId' => '42', 'variationId' => '43', 'quantity' => 2)),
    'customer' => array('billing_country' => 'BD'));
$settings = array('api_token' => 'fixture-only');
$fields = array(array('id' => 'billing_country', 'required' => true));
check_block(ReplyNextAI_Block_Checkout::order($payload, $settings, $fields, true) === null && !$calls, 'lookup cannot submit an unclaimed order');
$receipt = ReplyNextAI_Block_Checkout::order($payload, $settings, $fields);
check_block($receipt === array('orderId' => '100', 'orderNumber' => '100', 'status' => 'processing'), 'lost response recovers bound native order');
$before = $calls;
check_block(ReplyNextAI_Block_Checkout::order($payload, $settings, $fields) === $receipt && $before === $calls, 'replay never resubmits');
check_block(ReplyNextAI_Block_Checkout::order(array_replace($payload, array('customer' => array('billing_country' => 'DE'))), $settings, $fields, true) === null && $before === $calls, 'changed request cannot recover the other receipt');
$simulate_lost_response = false;
$custom_case = true;
$required_bd = array('customer' => array('properties' => array('billing_address' =>
    array('properties' => array('country' => array('const' => 'BD'))))));
$registry = array(
    'fixture/gift' => array('label' => 'Gift wrap', 'location' => 'order', 'type' => 'checkbox', 'required' => $required_bd),
    'fixture/door' => array('label' => 'Door', 'location' => 'contact', 'type' => 'select', 'options' => array(array('value' => 'front', 'label' => 'Front door'))),
    'fixture/unit' => array('label' => 'Unit', 'location' => 'address', 'type' => 'text'),
);
$discovered = ReplyNextAI_Block_Fields::discover($registry, 'BD', 'BD');
check_block($discovered[0]['required'] === true && !ReplyNextAI_Block_Fields::discover($registry, 'DE', 'DE')[0]['required'], 'country condition');
check_block(ReplyNextAI_Block_Fields::discover(array('fixture/unknown' => array('label' => 'Other', 'location' => 'order', 'required' => array('cart' => array())))) === null, 'unknown condition fails closed');
$dynamic = array_merge($fields, array(
    array('id' => 'billing_email', 'required' => true), array('id' => 'billing_city', 'required' => true), array('id' => 'shipping_country', 'required' => true),
    array('id' => 'shipping_city', 'required' => true),
), $discovered);
$adapter = new ReplyNextAI_Block_Checkout('https://store.example');
$payload['customer'] += array('billing_city' => 'Dhaka', 'billing_email' => 'test@example.test', 'shipping_city' => 'Sylhet', 'shipping_country' => 'BD',
    'fixture/gift' => 'true', 'fixture/door' => 'front', 'shipping~fixture/unit' => 'A5');
$quoted = $adapter->evaluate(array('shippingRateId' => 'flat_rate:7', 'paymentMethod' => 'cod') + $payload, $dynamic, false);
check_block($adapter->submit($quoted)['order_id'] === 100, 'dynamic checkout POST');
echo "Block Store API fixture passed\n";
