<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-replynextai-block-fields.php';
require_once __DIR__ . '/class-replynextai-checkout-fields.php';

/** Fixed codes only; never return Store API error text or customer data. */
final class ReplyNextAI_Block_Preview_Rejection extends RuntimeException {}

/** Native Store API transport. No browser cookies, customer login or shared WC cart. */
final class ReplyNextAI_Block_Checkout {
    private $token = '';
    private $origin;

    public function __construct($origin) { $this->origin = $origin; }

    public static function enabled() {
        return !defined('REPLYNEXTAI_BLOCK_COD') || true === REPLYNEXTAI_BLOCK_COD;
    }

    private function call($method, $route, $body = null, $claim = null) {
        $url = add_query_arg('rest_route', '/wc/store/v1/' . $route, $this->origin . '/');
        $args = array('method' => $method, 'timeout' => 'checkout' === $route && 'POST' === $method ? 7 : 2,
            'redirection' => 0, 'limit_response_size' => 65536, 'sslverify' => true,
            'headers' => array('Content-Type' => 'application/json', 'Cache-Control' => 'no-store'));
        if ($this->token) $args['headers']['Cart-Token'] = $this->token;
        if ($claim) {
            $args['headers']['X-ReplyNext-Block-Claim'] = $claim['key'];
            $args['headers']['X-ReplyNext-Block-Proof'] = hash_hmac('sha256', $claim['key'] . '.' . $this->token, $claim['hash']);
        }
        if ($body !== null) $args['body'] = wp_json_encode($body);
        $response = wp_safe_remote_request($url, $args);
        if (is_wp_error($response)) throw new RuntimeException();
        $status = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($data)) throw new RuntimeException();
        if ('GET' === $method && 'cart' === $route) {
            $token = wp_remote_retrieve_header($response, 'cart-token');
            if (!is_string($token) || !preg_match('/^[A-Za-z0-9._-]{20,2048}$/D', $token)) throw new RuntimeException();
            $this->token = $token;
        }
        return $data;
    }

    /** Discover core store fields using Woo country rules; unknown fields fail closed. */
    public static function requirements($country, $allowed_fields, $shipping_country = null, &$reason = null, &$discovery = null) {
        $reason = 'checkout_block';
        $package = '\Automattic\WooCommerce\Blocks\Package';
        $field_service = \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class;
        if (!class_exists($package) || !class_exists($field_service) || !isset(WC()->countries->get_allowed_countries()[$country])) return null;
        $registered = $package::container()->get($field_service)->get_additional_fields();
        $dynamic = ReplyNextAI_Block_Fields::enabled();
        $extra = $unknown = array();
        $unsupported = false;
        foreach ($registered as $id => $definition) {
            $field = $dynamic ? ReplyNextAI_Block_Fields::discover(array($id => $definition), $country, $shipping_country ?: $country) : null;
            if ($field === null) {
                $unsupported = true;
                $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $definition);
            } else $extra = array_merge($extra, $field);
        }
        $reason = 'checkout_fields';
        $fields = array();
        foreach (array('billing_', 'shipping_') as $prefix) {
            foreach (WC()->countries->get_address_fields('shipping_' === $prefix && $shipping_country ? $shipping_country : $country, $prefix) as $id => $definition) {
                $key = 'billing_' . substr($id, strlen($prefix));
                $required = !empty($definition['required']);
                if (!in_array($key, $allowed_fields, true) || !in_array($definition['type'] ?? 'text', array('text', 'email', 'tel', 'country', 'state'), true)) {
                    $unsupported = $unsupported || $required;
                    if (empty($definition['hidden'])) $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $definition);
                    continue;
                }
                if (!empty($definition['hidden'])) continue;
                if ($dynamic && 'shipping_' === $prefix) {
                    // Blank shipping fields use the billing address. A separate
                    // shipping country opts into Woo's destination requirements.
                    $definition['label'] = 'Shipping ' . ($definition['label'] ?? str_replace('_', ' ', substr($id, 9)));
                    $native = ReplyNextAI_Checkout_Fields::core($id, $definition, $shipping_country ?: $country, !!$shipping_country && $required, true);
                    if (!$native) { $unsupported = true; $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $definition); continue; }
                    $fields[$id] = $native;
                } else {
                    $native = $fields[$key] ?? ReplyNextAI_Checkout_Fields::core($key, $definition, $country, $required);
                    if (!$native) { $unsupported = true; $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $definition); continue; }
                    $native['required'] = $required || $native['required'];
                    $fields[$key] = $native;
                }
            }
        }
        // Country drives the address schema; require a confirmed country,
        // rather than substituting the merchant's base country at submission.
        if (isset($fields['billing_country'])) $fields['billing_country']['required'] = true;
        $all = array_merge(array_values($fields), $extra);
        $discovery = array('fields' => array_slice($all, 0, 32), 'unsupportedFields' => array_slice(array_values(array_filter($unknown)), 0, 32));
        if ($unsupported || !isset($fields['billing_country']) || count($all) > 32 ||
            ($shipping_country !== null && (!$dynamic || !isset(WC()->countries->get_shipping_countries()[$shipping_country])))) return null;
        $reason = 'checkout_block';
        if ('yes' !== get_option('woocommerce_enable_guest_checkout', 'yes') || (int) wc_get_price_decimals() !== 2) return null;
        // Native expected_total is required for the write path.
        $guarded = false;
        foreach (rest_get_server()->get_routes()['/wc/store/v1/checkout'] ?? array() as $route) {
            if (!empty($route['methods']['POST']) && isset($route['args']['expected_total'])) $guarded = true;
        }
        $gateway = WC()->payment_gateways()->payment_gateways()['cod'] ?? null;
        return $guarded && $gateway && 'WC_Gateway_COD' === get_class($gateway) && 'yes' === $gateway->enabled ? $all : null;
    }

    private static function money($minor) {
        if (!is_string($minor) || !preg_match('/^[0-9]{1,14}$/D', $minor)) throw new RuntimeException();
        $minor = str_pad($minor, 3, '0', STR_PAD_LEFT);
        return (ltrim(substr($minor, 0, -2), '0') ?: '0') . '.' . substr($minor, -2);
    }

    private static function clean_lines($lines) {
        if (!is_array($lines) || count($lines) !== 1 || !isset($lines[0])) throw new RuntimeException();
        $line = $lines[0];
        if (!is_array($line) || !is_string($line['productId'] ?? null) || !preg_match('/^[1-9][0-9]{0,17}$/D', $line['productId'])
            || !array_key_exists('variationId', $line) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 20) throw new RuntimeException();
        $variation = $line['variationId'];
        if ($variation !== null && (!is_string($variation) || !preg_match('/^[1-9][0-9]{0,17}$/D', $variation))) throw new RuntimeException();
        $parent = wc_get_product((int) $line['productId']);
        $product = $variation === null ? $parent : wc_get_product((int) $variation);
        if (!$parent || !$product || 'publish' !== $parent->get_status() || 'publish' !== $product->get_status()
            || ($variation === null ? !$parent->is_type('simple') : (!$parent->is_type('variable') || !$product->is_type('variation') || $product->get_parent_id() !== $parent->get_id()))) throw new RuntimeException();
        if ($variation !== null && (!$product->get_variation_attributes() || in_array('', $product->get_variation_attributes(), true))) throw new RuntimeException();
        return array($line, $product);
    }

    public function evaluate($payload, $fields, $options_only) {
        list($line, $product) = self::clean_lines($payload['lines'] ?? null);
        $customer = $payload['customer'] ?? null;
        if (!is_array($customer) || array_diff(array_keys($customer), array_column($fields, 'id'))) throw new RuntimeException();
        foreach ($fields as $field) if ($field['required'] && empty(trim($customer[$field['id']] ?? ''))) throw new RuntimeException();
        $billing = $shipping_input = $additional = $billing_extra = $shipping_extra = array();
        $definitions = array_column($fields, null, 'id');
        foreach ($customer as $key => $value) {
            if (!is_string($value) || strlen($value) > 255 || preg_match('/[\x00-\x1f<>]/', $value)) throw new RuntimeException();
            $value = ReplyNextAI_Block_Fields::native_value($definitions[$key], trim($value));
            if (strpos($key, 'billing~') === 0) $billing_extra[substr($key, 8)] = $value;
            elseif (strpos($key, 'shipping~') === 0) $shipping_extra[substr($key, 9)] = $value;
            elseif (strpos($key, '/') !== false) $additional[$key] = $value;
            elseif (strpos($key, 'shipping_') === 0) $shipping_input[substr($key, 9)] = $value;
            else $billing[substr($key, 8)] = $value;
        }
        if ($shipping_input && empty($shipping_input['country'])) throw new RuntimeException();
        $shipping = $shipping_input ?: array_diff_key($billing, array('email' => true, 'phone' => true));
        $this->addresses = array('billing_address' => $billing, 'shipping_address' => $shipping);
        $this->custom = array('additional_fields' => $additional, 'billing_address' => $billing + $billing_extra, 'shipping_address' => $shipping + $shipping_extra);
        $cart = $this->call('GET', 'cart');
        if (($cart['items'] ?? null) !== array()) throw new RuntimeException();
        $this->call('POST', 'cart/add-item', array('id' => $product->get_id(), 'quantity' => $line['quantity']));
        $cart = $this->call('POST', 'cart/update-customer', $this->addresses);
        $needs_shipping = $cart['needs_shipping'] ?? null;
        if (!is_bool($needs_shipping)) throw new RuntimeException();
        $packages = $cart['shipping_rates'] ?? array();
        $rates = array();
        $selected = $payload['shippingRateId'] ?? '';
        if ($needs_shipping) {
            if (count($packages) !== 1 || 0 !== ($packages[0]['package_id'] ?? null)) throw new ReplyNextAI_Block_Preview_Rejection('custom_shipping');
            foreach ($packages[0]['shipping_rates'] ?? array() as $rate) {
                if (!in_array($rate['method_id'] ?? null, array('flat_rate', 'free_shipping', 'local_pickup'), true) ||
                    !preg_match('/^[a-zA-Z0-9_:-]{1,1024}$/D', $rate['rate_id'] ?? '') || ($rate['currency_minor_unit'] ?? null) !== 2) throw new ReplyNextAI_Block_Preview_Rejection('custom_shipping');
                $rates[$rate['rate_id']] = array('id' => $rate['rate_id'], 'title' => sanitize_text_field($rate['name']), 'price' => self::money($rate['price']), 'currency' => $rate['currency_code']);
            }
            if ($options_only && '' === $selected && count($rates) !== 1) return self::options(true, $rates, '', false);
            if ($options_only && '' === $selected) $selected = array_key_first($rates);
            if (!isset($rates[$selected])) throw new ReplyNextAI_Block_Preview_Rejection($rates ? 'shipping_selection_changed' : 'shipping_unavailable');
            $cart = $this->call('POST', 'cart/select-shipping-rate', array('package_id' => 0, 'rate_id' => $selected));
            $confirmed = array_filter($cart['shipping_rates'][0]['shipping_rates'] ?? array(), static function ($rate) use ($selected) {
                return ($rate['rate_id'] ?? null) === $selected && true === ($rate['selected'] ?? null);
            });
            if (count($confirmed) !== 1) throw new RuntimeException();
        } elseif ('' !== $selected) throw new ReplyNextAI_Block_Preview_Rejection('shipping_selection_changed');

        $totals = $cart['totals'] ?? array();
        $items = $cart['items'] ?? array();
        if (count($items) !== 1 || ($items[0]['id'] ?? null) !== $product->get_id() || ($items[0]['quantity'] ?? null) !== $line['quantity']
            || !empty($cart['errors']) || !empty($cart['fees']) || !empty($cart['coupons'])
            || !empty($cart['extensions']) || !empty($items[0]['extensions'])
            || ($totals['currency_minor_unit'] ?? null) !== 2 || ($totals['currency_code'] ?? null) !== get_woocommerce_currency()) throw new RuntimeException();
        $cod = in_array('cod', $cart['payment_methods'] ?? array(), true);
        if ($options_only) return self::options($needs_shipping, $rates, $selected, $cod);
        if (!$cod || 'cod' !== ($payload['paymentMethod'] ?? null)) throw new ReplyNextAI_Block_Preview_Rejection('payment_unavailable');
        return array('currency' => $totals['currency_code'],
            'lines' => array(array('productId' => $line['productId'], 'variationId' => $line['variationId'], 'quantity' => $line['quantity'],
                'title' => sanitize_text_field($items[0]['name']), 'total' => self::money($items[0]['totals']['line_total']))),
            'subtotal' => self::money($totals['total_items']), 'shipping' => self::money($totals['total_shipping']), 'tax' => self::money($totals['total_tax']),
            'total' => self::money($totals['total_price']), 'shippingRateId' => $selected)
            + ($selected ? array('shippingRateTitle' => $rates[$selected]['title']) : array())
            + array('paymentMethod' => 'cod', 'optionsSelected' => true, 'checkoutAdapter' => 'block-cod-v1');
    }

    private $addresses = array();
    private $custom = array();

    private static function options($shipping, $rates, $selected, $cod) {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return array('shippingRequired' => $shipping, 'shippingRates' => array_values($rates), 'selectedRateId' => $selected ?: null,
            'paymentChoices' => $cod ? array(array('id' => 'cod', 'methods' => array(sanitize_text_field($gateways['cod']->get_title())))) : array());
    }

    public function submit($quote, $claim = null) {
        $native = ReplyNextAI_Block_Fields::enabled() ? $this->custom : $this->addresses;
        if (isset($native['additional_fields']) && !$native['additional_fields']) unset($native['additional_fields']);
        return $this->call('POST', 'checkout', $native + array('payment_method' => 'cod', 'payment_data' => array(),
            'create_account' => false, 'expected_total' => str_replace('.', '', $quote['total'])), $claim);
    }

    public static function order($payload, $options, $fields, $reconcile_only = false) {
        if (true !== ($payload['confirmed'] ?? null) || !is_string($payload['idempotencyKey'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $payload['idempotencyKey'])
            || ($payload['expectedQuote']['checkoutAdapter'] ?? null) !== 'block-cod-v1') return null;
        // Share Classic's key namespace so adapter changes cannot repeat an order.
        $key = 'replynextai_checkout_' . hash('sha256', $payload['companyId'] . '.' . $payload['siteUrl'] . '.' . $payload['idempotencyKey']);
        $hash = hash_hmac('sha256', wp_json_encode($payload, JSON_UNESCAPED_SLASHES), hash('sha256', $options['api_token']));
        $record = get_option($key, false);
        if ($record !== false) return self::recover($record, $key, $hash, $payload);
        if ($reconcile_only) return null;
        $review = $payload['expectedQuote'];
        $runtime = new self($payload['siteUrl']);
        $quote = $runtime->evaluate(array('paymentMethod' => $review['paymentMethod'], 'shippingRateId' => $review['shippingRateId']) + $payload, $fields, false);
        if ($quote !== $review) return null;
        // Constant claim value for racing identical requests; never remove or
        // retry a claim after ambiguous native submission.
        $record = array('adapter' => 'block-cod-v1', 'hash' => $hash, 'draft' => 0, 'quote' => $quote, 'company' => $payload['companyId']);
        if (isset($payload['termsAcceptance'])) $record['termsAcceptance'] = $payload['termsAcceptance'];
        global $wpdb;
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, maybe_serialize($record)));
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        if (1 !== $inserted) return self::recover(get_option($key), $key, $hash, $payload);
        try { $runtime->submit($quote, array('key' => $key, 'hash' => $hash)); } catch (Throwable $ignored) { /* Check native order; never POST again. */ }
        wp_cache_delete($key, 'options');
        return self::recover(get_option($key, false), $key, $hash, $payload);
    }

    /** Newer Store API defers creating the draft until POST. Bind that native
     * draft inside the submitting request, before payment or order completion. */
    public static function bind_native_draft($order, $request) {
        $key = $request->get_header('x-replynext-block-claim');
        if (!$key) return;
        $proof = $request->get_header('x-replynext-block-proof');
        $token = $request->get_header('cart-token');
        $record = preg_match('/^replynextai_checkout_[a-f0-9]{64}$/D', $key) ? get_option($key, false) : false;
        if (!self::enabled() || $request->get_method() !== 'POST' || $request->get_route() !== '/wc/store/v1/checkout'
            || !$token || !$proof || !is_array($record) || ($record['adapter'] ?? null) !== 'block-cod-v1'
            || !hash_equals(hash_hmac('sha256', $key . '.' . $token, $record['hash']), $proof)
            || $record['draft'] !== 0 || !$order->get_id() || !$order->has_status('checkout-draft')
            || $order->get_customer_id() !== 0 || $order->get_meta('_replynext_checkout_key')
            || !ReplyNextAI_Checkout::block_terms_acceptance_matches($record) || !self::matches_quote($order, $record['quote'])) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('replynext_claim_invalid', 'Checkout confirmation is no longer valid.', 409);
        }
        $order->update_meta_data('_replynext_checkout_key', $key);
        $order->update_meta_data('_replynext_checkout_hash', $record['hash']);
        $order->update_meta_data('_replynext_company_id', $record['company']);
        $order->update_meta_data('_replynext_block_cod', '1');
        $order->save_meta_data();
        $record['draft'] = $order->get_id();
        if (!update_option($key, $record, false)) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('replynext_claim_unavailable', 'Checkout confirmation could not be saved.', 409);
        }
    }

    private static function recover($record, $key, $hash, $payload) {
        if (!is_array($record) || ($record['adapter'] ?? null) !== 'block-cod-v1' || !hash_equals($record['hash'], $hash) || empty($record['draft'])) return null;
        if (isset($record['receipt'])) return $record['receipt'];
        $order = wc_get_order($record['draft']);
        $quote = $payload['expectedQuote'];
        if (!$order || $order->get_meta('_replynext_checkout_key') !== $key || $order->get_meta('_replynext_checkout_hash') !== $hash
            || (int) $order->get_meta('_replynext_company_id') !== $payload['companyId'] || $order->get_customer_id() !== 0
            || $order->get_payment_method() !== 'cod' || !$order->has_status(array('processing', 'on-hold'))
            || !self::matches_quote($order, $quote)) return null;
        $number = (string) $order->get_order_number();
        if (!$number || strlen($number) > 64 || preg_match('/[\x00-\x1f<>]/', $number)) return null;
        $order->set_created_via('replynext-ai');
        $order->save();
        $receipt = array('orderId' => (string) $order->get_id(), 'orderNumber' => $number, 'status' => $order->get_status());
        $record['receipt'] = $receipt;
        update_option($key, $record, false);
        return $receipt;
    }

    private static function matches_quote($order, $quote) {
        if ($order->get_currency() !== $quote['currency'] || wc_format_decimal($order->get_total(), 2) !== $quote['total']
            || wc_format_decimal($order->get_shipping_total(), 2) !== $quote['shipping'] || wc_format_decimal($order->get_total_tax(), 2) !== $quote['tax']) return false;
        $items = array_values($order->get_items());
        $line = $quote['lines'][0];
        $shipping = array_values($order->get_items('shipping'));
        $rate = $quote['shippingRateId'];
        if ($rate ? (count($shipping) !== 1 || $rate !== $shipping[0]->get_method_id() . ':' . $shipping[0]->get_instance_id()) : count($shipping) !== 0) return false;
        return count($items) === 1 && (string) $items[0]->get_product_id() === $line['productId'] &&
            ($items[0]->get_variation_id() ? (string) $items[0]->get_variation_id() : null) === $line['variationId'] &&
            (int) $items[0]->get_quantity() === $line['quantity'] && wc_format_decimal($items[0]->get_total(), 2) === $line['total'];
    }

    /** Runs in the loopback request before native COD processing. Ordinary
     * storefront orders have no matching ReplyNext atomic claim. */
    public static function guard_native_confirmation($order) {
        if ('1' !== $order->get_meta('_replynext_block_cod')) return;
        $key = $order->get_meta('_replynext_checkout_key');
        $record = is_string($key) && preg_match('/^replynextai_checkout_[a-f0-9]{64}$/D', $key) ? get_option($key, false) : false;
        if (!is_array($record) || ($record['adapter'] ?? null) !== 'block-cod-v1' ||
            !self::enabled() || (class_exists('ReplyNextAI_Checkout') && !ReplyNextAI_Checkout::block_terms_acceptance_matches($record)) ||
            ($record['draft'] ?? null) !== $order->get_id() || ($record['hash'] ?? null) !== $order->get_meta('_replynext_checkout_hash')
            || isset($record['receipt']) || $order->get_customer_id() !== 0 || $order->get_payment_method() !== 'cod'
            || !isset($record['quote']) || !self::matches_quote($order, $record['quote'])) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('replynext_quote_changed', 'Checkout details changed. Review a new quote.', 409);
        }
        if (isset($record['termsAcceptance'])) {
            $terms = $record['termsAcceptance'];
            $order->update_meta_data('_replynext_terms_page_id', $terms['pageId']);
            $order->update_meta_data('_replynext_terms_version', $terms['version']);
            $order->update_meta_data('_replynext_terms_accepted_at', gmdate('c', (int) floor($terms['acceptedAt'] / 1000)));
            $order->update_meta_data('_replynext_terms_accepted_via', 'replynext_chat');
            $order->save_meta_data();
        }
    }
}
