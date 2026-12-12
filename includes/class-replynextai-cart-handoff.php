<?php
if (!defined('ABSPATH')) exit;

final class ReplyNextAI_Cart_Handoff {
    private const TTL = 600;
    private const PARAM = 'replynext_cart';

    public static function checkout_url() {
        if (!function_exists('WC') || !function_exists('wc_get_checkout_url')) return null;
        $page = get_post((int) get_option('woocommerce_checkout_page_id'));
        $url = wc_get_checkout_url();
        $home = wp_parse_url(home_url('/'));
        $target = wp_parse_url($url);
        return $page && 'page' === $page->post_type && 'publish' === $page->post_status
            && 'https' === ($target['scheme'] ?? '') && ($home['host'] ?? '') === ($target['host'] ?? null)
            && ($home['port'] ?? 443) === ($target['port'] ?? 443)
            && !isset($target['user']) && !isset($target['pass']) && empty($target['fragment'])
            && !preg_match('~/(?:order-pay|order-received)(?:/|$)~i', $target['path'] ?? '')
            && (empty($target['query']) || preg_match('/^page_id=[1-9][0-9]*$/D', $target['query'])) ? $url : null;
    }

    private static function item($line) {
        if (!is_array($line) || count($line) !== 3 || !array_key_exists('variationId', $line)
            || !is_string($line['productId'] ?? null) || !preg_match('/^[1-9][0-9]{0,17}$/D', $line['productId'])
            || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 20) return null;
        $variation = $line['variationId'];
        if ($variation !== null && (!is_string($variation) || !preg_match('/^[1-9][0-9]{0,17}$/D', $variation))) return null;
        $parent = wc_get_product((int) $line['productId']);
        $product = $variation === null ? $parent : wc_get_product((int) $variation);
        if (!$parent || !$product || 'publish' !== $parent->get_status() || 'publish' !== $product->get_status()
            || ($variation === null ? !$parent->is_type('simple') : (!$parent->is_type('variable') || !$product->is_type('variation') || $product->get_parent_id() !== $parent->get_id()))
            || !$product->is_purchasable() || !$product->is_in_stock() || !$product->has_enough_stock($line['quantity'])
            || ($product->is_sold_individually() && $line['quantity'] !== 1)) return null;
        $attributes = $variation === null ? array() : $product->get_variation_attributes();
        if ($variation !== null && (!$attributes || in_array('', $attributes, true))) return null;
        return array($parent->get_id(), $line['quantity'], (int) $variation, $attributes);
    }

    private static function key($token) { return 'replynext_cart_' . hash('sha256', $token); }

    public static function mint($payload, $options) {
        $checkout = self::checkout_url();
        try {
            if (!$checkout || 2 !== ($payload['schemaVersion'] ?? null) || !self::item($payload['line'] ?? null)) return null;
            $token = bin2hex(random_bytes(32));
            $stored = array('line' => $payload['line'], 'binding' => hash('sha256', $options['api_token']), 'company' => $payload['companyId']);
            if (!set_transient(self::key($token), $stored, self::TTL)) return null;
            return array('schemaVersion' => 2, 'url' => add_query_arg(self::PARAM, $token, home_url('/')));
        } catch (Throwable $ignored) { return null; }
    }

    public static function redeem($options) {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, array('GET', 'POST'), true)) return;
        $token = 'POST' === $method ? ($_POST[self::PARAM] ?? null) : ($_GET[self::PARAM] ?? null);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) return;
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'");
        header('X-Robots-Tag: noindex, nofollow');
        $checkout = self::checkout_url();
        $key = self::key($token);
        $stored = get_transient($key);
        if (!$checkout || !$stored || empty($options['api_token']) || (int) $options['company_id'] !== $stored['company']
            || !hash_equals($stored['binding'], hash('sha256', $options['api_token']))) wp_die('This cart link has expired. Return to chat for a new link.', '', array('response' => 410));
        // Link previews must not change a customer's cart.
        if ('GET' === $method) {
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Continue to checkout</title><form method="post" action="' . esc_url(home_url('/')) . '"><input type="hidden" name="' . self::PARAM . '" value="' . esc_attr($token) . '"><button type="submit">Continue to checkout</button></form>';
            exit;
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        // Some in-app browsers omit Origin for same-origin form requests.
        // Trust only the browser's same-origin Fetch Metadata in those cases.
        if ($origin !== self::origin() && !('' === $origin && 'same-origin' === ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''))) wp_die('Invalid cart request.', '', array('response' => 403));
        if (!WC()->cart && function_exists('wc_load_cart')) wc_load_cart();
        $cart = WC()->cart;
        $item = self::item($stored['line']);
        if (!$cart || !$item || !$cart->is_empty()) {
            wp_die('Your cart was not changed. If it contains other items, finish or empty that cart, then try this link again before it expires.', '', array('response' => 409));
        }
        $claim = $key . '_used';
        // Schedule cleanup before claiming; retaining the claim past token TTL
        // prevents concurrent redemption even with an external object cache.
        if (!wp_next_scheduled('replynextai_cart_claim_expire', array($claim))
            && !wp_schedule_single_event(time() + self::TTL + 60, 'replynextai_cart_claim_expire', array($claim))) wp_die('Checkout unavailable.', '', array('response' => 503));
        if (!add_option($claim, 1, '', false)) wp_die('This cart link has already been used.', '', array('response' => 409));
        delete_transient($key);
        try {
            if (!apply_filters('woocommerce_add_to_cart_validation', true, ...$item) || !$cart->add_to_cart(...$item)) throw new RuntimeException();
        } catch (Throwable $ignored) {
            wp_die('The store could not add this item. Return to chat or select it on the store website.', '', array('response' => 409));
        }
        wp_safe_redirect($checkout, 303);
        exit;
    }

    private static function origin() {
        $p = wp_parse_url(home_url('/'));
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) && 443 !== (int) $p['port'] ? ':' . $p['port'] : '');
    }
}
