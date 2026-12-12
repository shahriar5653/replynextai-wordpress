<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-replynextai-checkout-fields.php';
require_once __DIR__ . '/class-replynextai-checkout-validation.php';

/** Signed classic-checkout runtime. Quotes are read-only; the separate create
 * handler requires a confirmed, operation-specific signed request and ledger.
 * Unsupported checkout rules fail closed. No persistent customer cart is used.
 */
final class ReplyNextAI_Checkout {
    const FIELDS = array('billing_first_name', 'billing_last_name', 'billing_phone', 'billing_email', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country');

    private static function response($data, $status = 200) {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    public static function handle($request, $options, $operation) {
        $raw = $request->get_body();
        $payload = $request->get_json_params();
        $timestamp = (string) $request->get_header('x-replynext-timestamp');
        $signature = (string) $request->get_header('x-replynext-signature');
        $parts = wp_parse_url(home_url('/'));
        $origin = is_array($parts) && isset($parts['scheme'], $parts['host']) && 'https' === $parts['scheme'] ? 'https://' . strtolower($parts['host']) . (isset($parts['port']) && 443 !== (int) $parts['port'] ? ':' . (int) $parts['port'] : '') : '';
        if (!in_array($operation, array('checkout-requirements', 'checkout-options', 'checkout-quote', 'checkout-create', 'checkout-handoff', 'checkout-reconcile'), true) || !$origin || empty($options['api_token']) || strlen($raw) > 16384 || !is_array($payload) || !isset($payload['companyId'], $payload['siteUrl']) || !is_int($payload['companyId']) || $payload['companyId'] !== (int) $options['company_id'] || $payload['companyId'] < 1 || $payload['siteUrl'] !== $origin || !preg_match('/^[0-9]{13}$/D', $timestamp) || abs(microtime(true) * 1000 - (float) $timestamp) >= 60000 || !preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            return self::response(array('success' => false, 'error' => 'Unauthorized checkout request'), 401);
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $operation . '.' . hash('sha256', $raw), hash('sha256', $options['api_token']));
        if (!hash_equals($expected, $signature)) return self::response(array('success' => false, 'error' => 'Unauthorized checkout request'), 401);
        // Translate the shopper's district/state name only after verifying the
        // signed request. WooCommerce stores the canonical code, not its label.
        if (isset($payload['customer']) && is_array($payload['customer'])) {
            $payload['customer'] = self::normalize_customer_state($payload['customer']);
        }
        $fields_by_operation = array(
            'checkout-handoff' => array('schemaVersion', 'line'),
            'checkout-create' => array('lines', 'customer', 'expectedQuote', 'idempotencyKey', 'confirmed', 'termsAcceptance'),
            'checkout-reconcile' => array('lines', 'customer', 'expectedQuote', 'idempotencyKey', 'confirmed', 'termsAcceptance'),
            'checkout-quote' => array('lines', 'customer', 'shippingRateId', 'paymentMethod'),
            'checkout-options' => array('lines', 'customer', 'shippingRateId'),
            'checkout-requirements' => array('country', 'shippingCountry', 'paymentMethod'),
        );
        $allowed = array_merge(array('companyId', 'siteUrl'), $fields_by_operation[$operation]);
        if (array_diff(array_keys($payload), $allowed)) return self::response(array('success' => false, 'error' => 'Invalid checkout request'), 400);
        try {
            if ('checkout-handoff' === $operation) {
                require_once __DIR__ . '/class-replynextai-cart-handoff.php';
                $result = ReplyNextAI_Cart_Handoff::mint($payload, $options);
                return self::response($result ? array('success' => true) + $result : array('success' => false), $result ? 200 : 409);
            }
            if ('checkout-reconcile' === $operation) {
                require_once __DIR__ . '/class-replynextai-block-checkout.php';
                $receipt = ReplyNextAI_Block_Checkout::order($payload, $options, array(), true);
                return self::response($receipt ? array('success' => true, 'receipt' => $receipt) : array('success' => false, 'code' => 'ORDER_OUTCOME_UNKNOWN'), $receipt ? 200 : 503);
            }
            if ('2' === (string) $request->get_header('x-replynext-checkout-schema') && self::block_page() &&
                ('checkout-requirements' === $operation || self::block_enabled())) {
                $result = self::block($payload, $operation, $options);
                if ('checkout-requirements' === $operation) $result->set_data(self::with_schema($result->get_data()));
                return $result;
            }
            if ('checkout-create' === $operation) {
                if (isset($payload['expectedQuote']['checkoutAdapter'])) return self::unsupported('checkout_block');
                if (!self::terms_acceptance_matches($payload)) return self::response(array('success' => false, 'code' => 'TERMS_ACCEPTANCE_REQUIRED', 'error' => 'Review and accept the current store terms before confirming.'), 409);
                require_once __DIR__ . '/class-replynextai-checkout-order.php';
                return ReplyNextAI_Checkout_Order::handle($payload, $options, static function ($continuation) use ($payload, $options) {
                    $quote_payload = $payload;
                    $reviewed = $payload['expectedQuote'];
                    if (true === ($reviewed['optionsSelected'] ?? false)) {
                        $quote_payload['paymentMethod'] = $reviewed['paymentMethod'] ?? null;
                        if ('' !== ($reviewed['shippingRateId'] ?? '')) $quote_payload['shippingRateId'] = $reviewed['shippingRateId'];
                    }
                    return self::runtime($quote_payload, 'checkout-quote', static function ($quote, $cart, $checkout, $gateway) use ($continuation, $payload) {
                        // Recheck the current published terms after the live quote and
                        // immediately before native validation/order creation.
                        if (!self::terms_acceptance_matches($payload)) return self::response(array('success' => false, 'code' => 'TERMS_CHANGED', 'error' => 'Store terms changed. Review them again before confirming.'), 409);
                        return $continuation($quote, $cart, $checkout, $gateway);
                    }, $options);
                });
            }
            $result = self::runtime($payload, $operation, null, $options);
            if ('checkout-requirements' !== $operation) return $result;
            $result->set_data(self::with_schema($result->get_data()));
            return $result;
        } catch (Throwable $ignored) {
            return self::response(array('success' => false, 'error' => 'Checkout operation unavailable'), 503);
        }
    }

    private static function block_page() {
        $page = function_exists('WC') ? get_post((int) get_option('woocommerce_checkout_page_id')) : null;
        return $page && 'page' === $page->post_type && 'publish' === $page->post_status && has_block('woocommerce/checkout', $page) ? $page : null;
    }

    private static function block_enabled() {
        require_once __DIR__ . '/class-replynextai-block-checkout.php';
        return ReplyNextAI_Block_Checkout::enabled();
    }

    private static function known_blocks($blocks) {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            if ($name && 'woocommerce/checkout' !== $name && !preg_match('~^woocommerce/checkout-[a-z-]+-block$~D', $name)) {
                $recognized = false;
                if (ReplyNextAI_Block_Fields::enabled()) {
                    foreach ((array) apply_filters('replynextai_block_compatibility_adapters', array()) as $adapter) {
                        if ($adapter instanceof ReplyNextAI_Block_Extension_Compatibility && $adapter->supports_checkout_block($name)) $recognized = true;
                    }
                }
                if (!$recognized) return false;
            }
            if (!self::known_blocks($block['innerBlocks'] ?? array())) return false;
        }
        return true;
    }

    private static function block($payload, $operation, $options) {
        $enabled = self::block_enabled();
        $needs_terms = self::terms_required() || (int) get_option('woocommerce_terms_page_id') > 0;
        $terms = $needs_terms && ReplyNextAI_Block_Fields::enabled() ? self::terms_snapshot(true) : null;
        $is_probe = 'checkout-requirements' === $operation;
        $compatible = $enabled && in_array($operation, array('checkout-requirements', 'checkout-options', 'checkout-quote', 'checkout-create'), true)
            && (!$needs_terms || $terms) && self::known_blocks(parse_blocks(self::block_page()->post_content))
            && (!isset($payload['paymentMethod']) || 'cod' === $payload['paymentMethod']);
        if (!$is_probe && !$compatible) return self::unsupported('checkout_block');
        try {
            $country = $payload['country'] ?? ($payload['customer']['billing_country'] ?? wc_get_base_location()['country']);
            $shipping = $payload['shippingCountry'] ?? ($payload['customer']['shipping_country'] ?? null);
            if (!is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country) || !isset(WC()->countries->get_allowed_countries()[$country])) {
                return self::response(array('success' => false, 'code' => 'INVALID_CHECKOUT_DESTINATION', 'invalidFields' => array('billing_country')), 400);
            }
            if ($shipping !== null && (!is_string($shipping) || !preg_match('/^[A-Z]{2}$/D', $shipping) || !isset(WC()->countries->get_shipping_countries()[$shipping]))) {
                return self::response(array('success' => false, 'code' => 'INVALID_CHECKOUT_DESTINATION', 'invalidFields' => array('shipping_country')), 400);
            }
            $fields = ReplyNextAI_Block_Checkout::requirements($country, self::FIELDS, $shipping, $reason, $discovery);
            if (!$compatible || !$fields) return self::unsupported(!$compatible ? 'checkout_block' : $reason, $is_probe ? ($discovery ?? array()) : array());
            if ('checkout-requirements' === $operation) {
                return self::response(array('success' => true, 'supported' => true, 'fields' => $fields, 'codAvailable' => true,
                    'checkoutOptions' => true, 'termsRequired' => (bool) $terms, 'nativeCheckoutUrl' => wc_get_checkout_url(), 'blockAdapter' => true)
                    + ($terms ? array('terms' => $terms) : array()) + array('discovery' => $discovery));
            }
            if ('checkout-create' === $operation) {
                if (!self::block_terms_acceptance_matches($payload)) return self::response(array('success' => false, 'code' => 'TERMS_ACCEPTANCE_REQUIRED'), 409);
                $receipt = ReplyNextAI_Block_Checkout::order($payload, $options, $fields);
                return self::response($receipt ? array('success' => true, 'receipt' => $receipt) : array('success' => false, 'code' => 'ORDER_OUTCOME_UNKNOWN'), $receipt ? 200 : 503);
            }
            foreach ($fields as $field) {
                if ($field['required'] && '' === trim($payload['customer'][$field['id']] ?? '')) {
                    return self::response(array('success' => true, 'supported' => false, 'code' => 'CUSTOMER_INFORMATION_REQUIRED', 'fields' => $fields));
                }
            }
            $runtime = new ReplyNextAI_Block_Checkout($payload['siteUrl']);
            $options_only = 'checkout-options' === $operation;
            return self::response(array('success' => true, 'supported' => true,
                ($options_only ? 'options' : 'quote') => $runtime->evaluate($payload, $fields, $options_only)));
        } catch (ReplyNextAI_Block_Preview_Rejection $failure) {
            return 'checkout-create' === $operation ? self::response(array('success' => false, 'code' => 'ORDER_OUTCOME_UNKNOWN'), 503) : self::unsupported($failure->getMessage());
        } catch (Throwable $ignored) {
            return 'checkout-create' === $operation ? self::response(array('success' => false, 'code' => 'ORDER_OUTCOME_UNKNOWN'), 503) : self::unsupported('runtime_unavailable');
        }
    }

    private static function with_schema($data) {
        require_once __DIR__ . '/class-replynextai-cart-handoff.php';
        $page = function_exists('WC') ? get_post((int) get_option('woocommerce_checkout_page_id')) : null;
        $mode = !$page ? 'unknown' : (has_block('woocommerce/checkout', $page) ? 'block' : (has_shortcode($page->post_content, 'woocommerce_checkout') ? 'classic' : 'unknown'));
        $data['checkoutSchema'] = array('version' => 2, 'mode' => $mode,
            'directAdapter' => !empty($data['supported']) ? (!empty($data['blockAdapter']) ? 'block-cod-v1' : 'classic') : null,
            'cartHandoff' => (bool) ReplyNextAI_Cart_Handoff::checkout_url());
        if (isset($data['discovery'])) {
            $data['checkoutSchema']['discovery'] = $data['discovery'];
            unset($data['discovery']);
        }
        return $data;
    }

    public static function admin_readiness($options) {
        if (!current_user_can('manage_options')) return array();
        try {
            if (self::block_page()) return self::with_schema(self::block(array(), 'checkout-requirements', $options)->get_data());
            return self::with_schema(self::runtime(array(), 'checkout-requirements', null, $options, true)->get_data());
        } catch (Throwable $ignored) {
            return array('success' => true, 'supported' => false, 'code' => 'NATIVE_CHECKOUT_REQUIRED', 'reason' => 'runtime_unavailable');
        }
    }

    private static function runtime($payload, $operation, $continuation, $options, $admin_probe = false) {
            if (array_key_exists('paymentMethod', $payload) && !in_array($payload['paymentMethod'], array('cod', 'unpaid'), true)) return self::unsupported();
            if (array_key_exists('shippingRateId', $payload) && (!self::valid_rate_id($payload['shippingRateId']) || ('checkout-quote' === $operation && !isset($payload['paymentMethod'])))) return self::unsupported();
            if (!class_exists('WC_Gateway_COD') && defined('WC_ABSPATH') && is_readable(WC_ABSPATH . 'includes/gateways/cod/class-wc-gateway-cod.php')) require_once WC_ABSPATH . 'includes/gateways/cod/class-wc-gateway-cod.php';
            if (!function_exists('WC')) return self::unsupported('woocommerce_inactive');
            if (!class_exists('WC_Cart') || !class_exists('WC_Checkout') || !class_exists('WC_Session') || !class_exists('WC_Customer') || !class_exists('WC_Gateway_COD') || (!$admin_probe && is_user_logged_in())) return self::unsupported('runtime_unavailable');
            // Block checkout extensions have a separate field system; do not
            // pretend the classic field API covers those requirements.
            $page = get_post((int) get_option('woocommerce_checkout_page_id'));
            if (!$page || 'publish' !== ($page->post_status ?? '') || 'page' !== ($page->post_type ?? '')) return self::unsupported('checkout_page_missing');
            if (has_block('woocommerce/checkout', $page)) return self::unsupported('checkout_block');
            return self::isolated($payload, $operation, $continuation, $options);
    }

    private static function terms_required() {
        return function_exists('wc_terms_and_conditions_checkbox_enabled') && wc_terms_and_conditions_checkbox_enabled();
    }

    /** Current, published WooCommerce terms page and content revision. */
    private static function terms_snapshot($block = false) {
        if (!$block && !self::terms_required()) return null;
        $page_id = absint(get_option('woocommerce_terms_page_id', 0));
        $page = $page_id ? get_post($page_id) : null;
        if (!$page || 'publish' !== ($page->post_status ?? '') || 'page' !== ($page->post_type ?? '')) return null;
        $title = sanitize_text_field(get_the_title($page_id));
        $url = get_permalink($page_id);
        $site = wp_parse_url(home_url('/'));
        $target = wp_parse_url($url);
        if (!$title || strlen($title) > 160 || !is_array($site) || !is_array($target) || 'https' !== strtolower($target['scheme'] ?? '') || strtolower($target['host'] ?? '') !== strtolower($site['host'] ?? '') || (int) ($target['port'] ?? 443) !== (int) ($site['port'] ?? 443) || !empty($target['user']) || !empty($target['pass']) || !empty($target['fragment'])) return null;
        $content = (string) ($page->post_content ?? '');
        $version = hash('sha256', $page_id . "\n" . (string) ($page->post_modified_gmt ?? '') . "\n" . $title . "\n" . $content);
        return array('pageId' => $page_id, 'title' => $title, 'url' => esc_url_raw($url), 'version' => $version);
    }

    private static function terms_acceptance_matches($payload) {
        if (!self::terms_required()) return empty($payload['termsAcceptance']);
        return self::matches_terms_snapshot(self::terms_snapshot(), $payload);
    }

    public static function block_terms_acceptance_matches($payload) {
        if (!self::terms_required() && !(int) get_option('woocommerce_terms_page_id')) return empty($payload['termsAcceptance']);
        return ReplyNextAI_Block_Fields::enabled() && self::matches_terms_snapshot(self::terms_snapshot(true), $payload);
    }

    private static function matches_terms_snapshot($terms, $payload) {
        $acceptance = $payload['termsAcceptance'] ?? null;
        if (!$terms) return false;
        if (!is_array($acceptance) || array_diff(array_keys($acceptance), array('pageId', 'version', 'acceptedAt')) || (int) ($acceptance['pageId'] ?? 0) !== $terms['pageId'] || !is_string($acceptance['version'] ?? null) || !hash_equals($terms['version'], $acceptance['version']) || !is_int($acceptance['acceptedAt'] ?? null)) return false;
        $now = (int) floor(microtime(true) * 1000);
        return $acceptance['acceptedAt'] <= $now + 30000 && $now - $acceptance['acceptedAt'] <= 300000;
    }

    private static function unsupported($reason = 'unsupported_configuration', $discovery = array()) {
        $url = 'checkout_page_missing' !== $reason && function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '';
        return self::response(array('success' => true, 'supported' => false, 'code' => 'NATIVE_CHECKOUT_REQUIRED', 'reason' => $reason)
            + ($url ? array('nativeCheckoutUrl' => $url) : array()) + ($discovery ? array('discovery' => $discovery) : array()));
    }

    private static function valid_rate_id($id) {
        return is_string($id) && strlen($id) <= 128 && preg_match('/^[a-z0-9_-]+(?::[a-z0-9_-]+)?$/D', $id);
    }

    private static function gateways($available) {
        if (!is_callable(array(WC(), 'payment_gateways'))) return array();
        $registry = WC()->payment_gateways();
        return (array) ($available ? $registry->get_available_payment_gateways() : $registry->payment_gateways());
    }

    private static function payment_titles($gateways, $legacy = false) {
        $titles = array();
        foreach ($gateways as $id => $gateway) {
            if ('cod' === $id || ($legacy && in_array($id, array('bacs', 'cheque'), true)) || 'yes' !== ($gateway->enabled ?? 'no')) continue;
            $title = sanitize_text_field(is_callable(array($gateway, 'get_title')) ? $gateway->get_title() : ($gateway->title ?? ''));
            if ('' === $title || strlen($title) > 120) continue;
            $titles[] = $title;
        }
        $titles = array_values(array_unique($titles));
        return count($titles) <= 12 ? $titles : array();
    }

    private static function choices_response($shipping_required, $rates, $selected, $payments) {
        return self::response(array('success' => true, 'supported' => true, 'options' => array(
            'shippingRequired' => $shipping_required, 'shippingRates' => $rates, 'selectedRateId' => $selected, 'paymentChoices' => $payments,
        )));
    }

    private static function remove_hooks($object) {
        global $wp_filter;
        if (!$object || !is_array($wp_filter)) return;
        foreach ($wp_filter as $tag => $hook) {
            if (!is_object($hook) || !isset($hook->callbacks)) continue;
            foreach ($hook->callbacks as $priority => $callbacks) foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && isset($function[0]) && $function[0] === $object) remove_filter($tag, $function, $priority);
            }
        }
    }

    private static function isolated($payload, $operation, $continuation, $options) {
        $wc = WC();
        $previous = array('cart' => $wc->cart, 'customer' => $wc->customer, 'session' => $wc->session);
        $shipping = $wc->shipping();
        $previous_shipping = array('packages' => $shipping->packages, 'shipping_methods' => $shipping->shipping_methods, 'shipping_classes' => $shipping->shipping_classes);
        $cart = null; $checkout = null; $gateway = null;
        // Session handlers are never initialized: this object only holds data
        // in memory and cannot save a session or emit a session cookie.
        $session = new class extends WC_Session {
            public function has_session() { return false; }
            public function set_customer_session_cookie($set) {}
            public function save_data($old_session_key = 0) {}
        };
        $disable_session_hooks = static function () { return false; };
        $checkout_context = static function () { return true; };
        try {
            $wc->session = $session;
            $wc->customer = new WC_Customer(0, false);
            $shipping->packages = array(); $shipping->shipping_methods = null;
            $customer = isset($payload['customer']) && is_array($payload['customer']) ? $payload['customer'] : array();
            $base = wc_get_base_location();
            $country = isset($payload['country']) ? $payload['country'] : (isset($customer['billing_country']) ? $customer['billing_country'] : $base['country']);
            if (!is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country) || !isset($wc->countries->get_allowed_countries()[$country])) return self::response(array('success' => false, 'code' => 'INVALID_CHECKOUT_DESTINATION', 'invalidFields' => array('billing_country')), 400);
            $wc->customer->set_billing_country($country); $wc->customer->set_shipping_country($country);
            foreach ($customer as $key => $value) {
                if (!in_array($key, self::FIELDS, true) || !is_string($value) || strlen($value) > 255 || preg_match('/[\x00-\x1f<>]/', $value)) return self::response(array('success' => false, 'error' => 'Invalid checkout information'), 400);
                $setter = 'set_' . $key;
                $wc->customer->$setter(trim($value));
                $shipping_setter = 'set_' . str_replace('billing_', 'shipping_', $key);
                if (is_callable(array($wc->customer, $shipping_setter))) $wc->customer->$shipping_setter(trim($value));
            }
            $wc->customer->set_calculated_shipping(true);
            // Same official checkout conditional as the storefront, scoped to
            // this isolated native checkout. Do not emulate an admin, browser
            // session, or the entire page lifecycle.
            add_filter('woocommerce_is_checkout', $checkout_context, PHP_INT_MAX);
            add_filter('woocommerce_cart_session_initialize', $disable_session_hooks, PHP_INT_MAX);
            try { $cart = new WC_Cart(); } finally { remove_filter('woocommerce_cart_session_initialize', $disable_session_hooks, PHP_INT_MAX); }
            $wc->cart = $cart;
            if ('checkout-requirements' !== $operation && isset($payload['lines'])) {
                $lines = self::products($payload['lines']);
                if (false === $lines) return self::unsupported('product_unavailable');
                // Native hooks can inspect this isolated cart; no add-to-cart
                // side effects or browser cart/session are used.
                $cart->set_cart_contents($lines);
            }
            $checkout = new WC_Checkout();
            $fields = self::fields($checkout->get_checkout_fields(), $country, $unknown, $unsupported);
            $is_probe = 'checkout-requirements' === $operation;
            $callbacks = ReplyNextAI_Checkout_Validation::blockers($payload['paymentMethod'] ?? 'cod');
            $discovery = $is_probe ? array('fields' => $fields, 'unsupportedFields' => $unknown, 'validationCallbacks' => $callbacks) : array();
            if (2 !== (int) wc_get_price_decimals()) return self::unsupported('currency_precision', $discovery);
            if (self::terms_required() && !self::terms_snapshot()) return self::unsupported('terms_unavailable', $discovery);
            if ($checkout->is_registration_required()) return self::unsupported('guest_checkout_disabled', $discovery);
            if ($unsupported) return self::unsupported('checkout_fields', $discovery);
            if ($callbacks) return self::unsupported('checkout_validation', $discovery);
            $gateway = new WC_Gateway_COD();
            $cod = 'yes' === $gateway->enabled;
            $selected_payment = $payload['paymentMethod'] ?? null;
            $show_options = 'checkout-options' === $operation;
            $modern = $show_options || null !== $selected_payment;
            // An existing merchant's consent was only for COD-disabled stores.
            // Offering both requires the separate explicit WordPress opt-in.
            $links_enabled = '1' === ($options['chat_payment_links_enabled'] ?? '0') && (!$cod || '1' === ($options['chat_payment_links_with_cod'] ?? '0')) &&
                !ReplyNextAI_Checkout_Validation::blockers('unpaid');
            $configured = $links_enabled ? self::gateways(false) : array();
            $website_payment = (bool) self::payment_titles($configured);
            $unpaid = 'unpaid' === $selected_payment || (!$cod && null === $selected_payment && $website_payment);
            if ((!$cod && !$website_payment) || ('unpaid' === $selected_payment && !$website_payment) || ('cod' === $selected_payment && !$cod)) return self::unsupported('payment_unavailable', $discovery);
            if ($unpaid) {
                foreach ($fields as &$field) if ('billing_email' === $field['id']) $field['required'] = true;
                unset($field);
                if (!in_array('billing_email', array_column($fields, 'id'), true)) $fields[] = array('id' => 'billing_email', 'label' => 'Email address', 'type' => 'email', 'required' => true);
            }
            if ('checkout-requirements' === $operation) {
                $terms = self::terms_snapshot();
                return self::response(array('success' => true, 'supported' => true, 'fields' => $fields, 'codAvailable' => $cod, 'checkoutOptions' => true, 'termsRequired' => (bool) $terms) + ($terms ? array('terms' => $terms) : array()) + ($website_payment ? array('onlinePaymentAvailable' => true) : array()) + ($unpaid ? array('paymentMethod' => 'unpaid') : array()) + (function_exists('wc_get_checkout_url') ? array('nativeCheckoutUrl' => wc_get_checkout_url()) : array()));
            }
            if (!$modern && $unpaid && !self::payment_titles($configured, true)) return self::unsupported();
            if (!isset($payload['lines'], $payload['customer']) || !is_array($payload['customer'])) return self::response(array('success' => false, 'error' => 'Invalid checkout information'), 400);
            foreach ($fields as $field) if ($field['required'] && (!isset($customer[$field['id']]) || !strlen(trim($customer[$field['id']])))) return self::response(array('success' => true, 'supported' => false, 'code' => 'CUSTOMER_INFORMATION_REQUIRED', 'fields' => $fields));
            $invalid = self::invalid_address_fields($customer, $country);
            foreach ($fields as $field) if ('select' === $field['type'] && !empty($customer[$field['id']]) &&
                !in_array($customer[$field['id']], array_column($field['options'], 'value'), true)) $invalid[] = $field['id'];
            if ($invalid) return self::response(array('success' => false, 'code' => 'INVALID_CHECKOUT_DESTINATION', 'invalidFields' => $invalid, 'error' => 'Invalid checkout information'), 400);
            // Reject unsupported shipping providers BEFORE their rate callbacks
            // run (those callbacks can make remote carrier requests).
            $shipping_required = $cart->needs_shipping();
            $requested_rate = $payload['shippingRateId'] ?? null;
            if (!$shipping_required && null !== $requested_rate) return self::unsupported('shipping_selection_changed');
            if ($shipping_required) {
                if (!isset($wc->countries->get_shipping_countries()[$country])) return $show_options && null === $requested_rate ? self::choices_response(true, array(), null, array()) : self::unsupported('shipping_unavailable');
                $packages = $cart->get_shipping_packages();
                if (count($packages) !== 1 || !class_exists('WC_Shipping_Zones')) return self::unsupported('custom_shipping');
                $package = reset($packages);
                $methods = WC_Shipping_Zones::get_zone_matching_package($package)->get_shipping_methods(true);
                if (!$methods && $show_options && null === $requested_rate) return self::choices_response(true, array(), null, array());
                if (!$methods) return self::unsupported('shipping_unavailable');
                if (count($methods) > 20 || (!$modern && count($methods) !== 1)) return self::unsupported('custom_shipping');
                $method_classes = $modern ? array('WC_Shipping_Flat_Rate', 'WC_Shipping_Free_Shipping', 'WC_Shipping_Local_Pickup') : array('WC_Shipping_Flat_Rate', 'WC_Shipping_Free_Shipping');
                foreach ($methods as $method) if (!in_array(get_class($method), $method_classes, true)) return self::unsupported('custom_shipping');
            }
            $cart->calculate_totals();
            if ((float) $cart->get_fee_total() !== 0.0 || (float) $cart->get_discount_total() !== 0.0 || count($cart->get_cart()) !== count($lines)) return self::unsupported('custom_totals');
            $rate_id = '';
            $rate_title = '';
            $shipping_rates = array();
            if ($shipping_required) {
                $packages = $shipping->get_packages();
                if (count($packages) !== 1) return self::unsupported();
                $package = reset($packages);
                $rates = $package['rates'] ?? array();
                if (!$rates && $show_options && null === $requested_rate) return self::choices_response(true, array(), null, array());
                if (!$rates) return self::unsupported('shipping_unavailable');
                if (count($rates) > 20 || (!$modern && count($rates) !== 1)) return self::unsupported('custom_shipping');
                $method_ids = $modern ? array('flat_rate', 'free_shipping', 'local_pickup') : array('flat_rate', 'free_shipping');
                foreach ($rates as $rate) {
                    $id = (string) $rate->get_id();
                    if (!in_array($rate->get_method_id(), $method_ids, true) || !self::valid_rate_id($id) || isset($shipping_rates[$id])) return self::unsupported('custom_shipping');
                    // Read legacy quotes without changing their persisted shape.
                    $title = $modern ? sanitize_text_field($rate->get_label()) : '';
                    if ($modern && ('' === $title || strlen($title) > 120)) return self::unsupported();
                    $shipping_rates[$id] = array('id' => $id, 'title' => $title, 'price' => $modern ? self::money($rate->get_cost()) : '', 'currency' => get_woocommerce_currency());
                }
                if ($show_options && null === $requested_rate && count($shipping_rates) > 1) return self::choices_response(true, array_values($shipping_rates), null, array());
                // A modern quote/order must carry the exact reviewed shipping ID.
                if ($modern && !$show_options && null === $requested_rate) return self::unsupported();
                $rate_id = $requested_rate ?? array_key_first($shipping_rates);
                if (!isset($shipping_rates[$rate_id])) return self::unsupported('shipping_selection_changed');
                $rate_title = $shipping_rates[$rate_id]['title'];
                $session->set('chosen_shipping_methods', array($rate_id));
                $cart->calculate_totals();
                if (!$cart->has_calculated_shipping() || ($modern && array($rate_id) !== $session->get('chosen_shipping_methods'))) return self::unsupported();
            }
            if ((float) $cart->get_fee_total() !== 0.0 || (float) $cart->get_discount_total() !== 0.0 || count($cart->get_cart()) !== count($lines)) return self::unsupported('custom_totals');
            if ($modern) {
                $available = self::gateways(true);
                $payments = array();
                $cod_title = isset($available['cod']) ? sanitize_text_field($available['cod']->get_title()) : '';
                if ($cod && isset($available['cod']) && $gateway->is_available() && '' !== $cod_title && strlen($cod_title) <= 120) $payments['cod'] = array('id' => 'cod', 'methods' => array($cod_title));
                $titles = $website_payment && (float) $cart->get_total('edit') > 0 ? self::payment_titles($available) : array();
                if ($titles) $payments['unpaid'] = array('id' => 'unpaid', 'methods' => $titles);
                if ($show_options) return self::choices_response($shipping_required, array_values($shipping_rates), $rate_id ?: null, array_values($payments));
                if (!isset($payments[$selected_payment])) return self::unsupported('payment_unavailable');
            } elseif ((!$unpaid && (!$cod || !$gateway->is_available())) || ($unpaid && (!self::payment_titles(self::gateways(true), true) || (float) $cart->get_total('edit') <= 0))) return self::unsupported('payment_unavailable');
            $quoted = array();
            foreach ($cart->get_cart() as $key => $item) {
                if (!isset($lines[$key]) || $item['quantity'] !== $lines[$key]['quantity'] || $item['product_id'] !== $lines[$key]['product_id'] || $item['variation_id'] !== $lines[$key]['variation_id']) return self::unsupported();
                $quoted[] = array('productId' => (string) $item['product_id'], 'variationId' => $item['variation_id'] ? (string) $item['variation_id'] : null, 'quantity' => $item['quantity'], 'title' => sanitize_text_field($item['data']->get_name()), 'total' => self::money($item['line_total']));
            }
            $quote = array('currency' => get_woocommerce_currency(), 'lines' => $quoted, 'subtotal' => self::money($cart->get_cart_contents_total()), 'shipping' => self::money($cart->get_shipping_total()), 'tax' => self::money($cart->get_total_tax()), 'total' => self::money($cart->get_total('edit')), 'shippingRateId' => $rate_id)
                + ($rate_title ? array('shippingRateTitle' => $rate_title) : array()) + array('paymentMethod' => $unpaid ? 'unpaid' : 'cod') + ($modern ? array('optionsSelected' => true) : array());
            return $continuation ? $continuation($quote, $cart, $checkout, $gateway) : self::response(array('success' => true, 'supported' => true, 'quote' => $quote));
        } finally {
            remove_filter('woocommerce_is_checkout', $checkout_context, PHP_INT_MAX);
            self::remove_hooks($cart); self::remove_hooks($checkout); self::remove_hooks($gateway);
            $wc->cart = $previous['cart']; $wc->customer = $previous['customer']; $wc->session = $previous['session'];
            foreach ($previous_shipping as $key => $value) $shipping->$key = $value;
        }
    }

    private static function fields($groups, $country, &$unknown, &$unsupported) {
        $fields = array();
        $unknown = array();
        $unsupported = false;
        foreach ($groups as $group => $items) foreach ($items as $id => $field) {
            // Classic chat fixes ship_to_different_address=false. Native checkout
            // validates billing and mirrors it; inactive shipping fields must
            // not reintroduce fields removed by the merchant's billing editor.
            if ('account' === $group || (!empty($field['hidden']) && empty($field['required']))) continue;
            if ('shipping' === $group) {
                $mirrored = 'billing_' . substr($id, strlen('shipping_'));
                if (!empty($field['required']) && (0 !== strpos($id, 'shipping_') || !in_array($mirrored, self::FIELDS, true) ||
                    !in_array($field['type'] ?? 'text', array('text', 'email', 'tel', 'country', 'state'), true))) {
                    $unsupported = true;
                    $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $field);
                }
                continue;
            }
            if ('order_comments' === $id && empty($field['required'])) continue;
            if (in_array($id, array('billing_company', 'shipping_company'), true) && empty($field['required'])) continue;
            $mapped = $id;
            $native = in_array($mapped, self::FIELDS, true) && empty($field['hidden'])
                ? ReplyNextAI_Checkout_Fields::core($mapped, $field, $country, !empty($field['required'])) : null;
            if (!$native) {
                $unsupported = true;
                $unknown[] = ReplyNextAI_Checkout_Fields::unsupported($id, $field);
                continue;
            }
            $fields[$mapped] = $native;
        }
        $unknown = array_slice(array_values(array_filter($unknown)), 0, 32);
        return array_values($fields);
    }

    private static function invalid_address_fields($customer, $country) {
        $invalid = array();
        if (isset($customer['billing_email']) && '' !== $customer['billing_email'] && !is_email($customer['billing_email'])) $invalid[] = 'billing_email';
        if (isset($customer['billing_phone']) && '' !== $customer['billing_phone'] && !WC_Validation::is_phone($customer['billing_phone'])) $invalid[] = 'billing_phone';
        $states = WC()->countries->get_states($country);
        if (is_array($states) && count($states) && !empty($customer['billing_state']) && !isset($states[$customer['billing_state']])) $invalid[] = 'billing_state';
        if (!empty($customer['billing_postcode']) && !WC_Validation::is_postcode($customer['billing_postcode'], $country)) $invalid[] = 'billing_postcode';
        return $invalid;
    }

    private static function normalize_customer_state($customer) {
        if (!isset($customer['billing_country'], $customer['billing_state']) || !is_string($customer['billing_country']) || !is_string($customer['billing_state']) || !function_exists('WC')) return $customer;
        $countries = WC()->countries;
        if (!$countries || !is_callable(array($countries, 'get_states'))) return $customer;
        $states = $countries->get_states($customer['billing_country']);
        if (!is_array($states) || !$states) return $customer;
        $input = trim($customer['billing_state']);
        if (isset($states[$input])) return $customer;
        $fold = static function ($value) {
            $value = trim((string) $value);
            if (function_exists('remove_accents')) $value = remove_accents($value);
            return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        };
        $needle = $fold($input);
        $matches = array();
        foreach ($states as $code => $label) {
            if ($needle === $fold($code) || $needle === $fold($label)) $matches[] = $code;
        }
        // Never guess when translated labels collide. Normal validation will
        // reject the unresolved value and keep the order unsubmitted.
        if (1 === count($matches)) $customer['billing_state'] = (string) $matches[0];
        return $customer;
    }

    private static function products($requested) {
        if (!is_array($requested) || count($requested) < 1 || count($requested) > 10 || array_keys($requested) !== range(0, count($requested) - 1)) return false;
        $items = array(); $stock = array();
        foreach ($requested as $line) {
            if (!is_array($line) || array_diff(array_keys($line), array('productId', 'variationId', 'quantity')) || !isset($line['productId'], $line['quantity']) || !is_string($line['productId']) || !preg_match('/^[1-9][0-9]{0,17}$/D', $line['productId']) || !is_int($line['quantity']) || $line['quantity'] < 1 || $line['quantity'] > 20) return false;
            if ((float) $line['productId'] > PHP_INT_MAX) return false;
            $id = (int) $line['productId']; $variation_id = isset($line['variationId']) ? $line['variationId'] : null;
            if (null !== $variation_id && (!is_string($variation_id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $variation_id) || (float) $variation_id > PHP_INT_MAX)) return false;
            $parent = wc_get_product($id);
            if (!$parent || 'publish' !== $parent->get_status() || !$parent->is_visible() || post_password_required($id)) return false;
            $product = $variation_id ? wc_get_product((int) $variation_id) : $parent;
            if (!$product || ($variation_id ? (!$parent->is_type('variable') || !$product->is_type('variation') || $product->get_parent_id() !== $id || in_array('', $product->get_variation_attributes(), true)) : !$product->is_type('simple')) || 'publish' !== $product->get_status() || !$product->is_purchasable() || !$product->is_in_stock() || $product->backorders_allowed() || ($product->is_sold_individually() && $line['quantity'] !== 1)) return false;
            $stock_id = $product->get_stock_managed_by_id();
            $stock[$stock_id] = isset($stock[$stock_id]) ? $stock[$stock_id] + $line['quantity'] : $line['quantity'];
            $owner = wc_get_product($stock_id);
            if (!$owner || ($owner->is_sold_individually() && $stock[$stock_id] > 1) || !function_exists('wc_get_held_stock_quantity') || !$owner->has_enough_stock($stock[$stock_id] + max(0, wc_get_held_stock_quantity($owner)))) return false;
            $key = $id . ':' . (string) $variation_id;
            if (isset($items[$key])) return false;
            $items[$key] = array('key' => $key, 'product_id' => $id, 'variation_id' => $variation_id ? (int) $variation_id : 0, 'variation' => $variation_id ? $product->get_variation_attributes() : array(), 'quantity' => $line['quantity'], 'data' => $product, 'data_hash' => wc_get_cart_item_data_hash($product), 'line_total' => 0, 'line_subtotal' => 0);
        }
        return $items;
    }

    private static function money($value) {
        $amount = wc_format_decimal($value, 2);
        if (!is_string($amount) || !preg_match('/^(0|[1-9][0-9]{0,9})\.[0-9]{2}$/D', $amount)) throw new RuntimeException('Unsupported checkout amount');
        return $amount;
    }
}
