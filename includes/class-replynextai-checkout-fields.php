<?php
if (!defined('ABSPATH')) exit;

/** Safe, displayable subset of the native WooCommerce field definition. */
final class ReplyNextAI_Checkout_Fields {
    private static function text($value, $limit) {
        if (!is_string($value)) return '';
        $text = trim(str_replace(array(':', '='), '', sanitize_text_field($value)));
        return strlen($text) <= $limit ? $text : '';
    }

    public static function unsupported($id, $definition) {
        if (!is_string($id) || !preg_match('#^[a-zA-Z0-9_~/.-]{1,120}$#D', $id)) return null;
        $required = $definition['required'] ?? false;
        return array('id' => $id, 'label' => self::text($definition['label'] ?? '', 100) ?: $id,
            'required' => is_bool($required) ? $required : null,
            'conditional' => is_array($required) || is_array($definition['hidden'] ?? false));
    }

    public static function core($id, $definition, $country, $required, $conditional = false) {
        $label = self::text($definition['label'] ?? '', 100);
        $type = $definition['type'] ?? 'text';
        if (!in_array($type, array('text', 'email', 'tel', 'country', 'state', 'select'), true)) return null;
        // Native country, state, email, phone and postcode checks remain in Woo.
        // A validation rule that needs a different field or frontend state is not portable.
        $rules = array('email' => 'email', 'phone' => 'phone', 'postcode' => 'postcode', 'state' => 'state', 'country' => 'country');
        $key = preg_replace('/^(?:billing|shipping)_/', '', $id);
        foreach ((array) ($definition['validate'] ?? array()) as $rule) if ($rule !== ($rules[$key] ?? null)) return null;
        if (!empty($definition['custom_attributes']) || !is_bool($definition['required'] ?? false)) return null;
        if (!$label) $label = ucfirst(str_replace('_', ' ', $id));
        $options = 'country' === $type ? ('shipping_' === substr($id, 0, 9) ? WC()->countries->get_shipping_countries() : WC()->countries->get_allowed_countries())
            : ('state' === $type ? WC()->countries->get_states($country) : ('select' === $type ? ($definition['options'] ?? array()) : array()));
        $choices = array();
        foreach ((array) $options as $value => $choice_label) {
            if ('' === (string) $value) continue; // Native select placeholder.
            $safe = self::text($choice_label, 100);
            if (!$safe || !preg_match('/^[^\x00-\x1f<>:=]{1,80}$/D', (string) $value)) return null;
            $choices[] = array('value' => (string) $value, 'label' => $safe);
        }
        if (count($choices) > ('select' === $type ? 20 : 250) || ('select' === $type && !$choices)) return null;
        return array('id' => $id, 'label' => $label, 'required' => (bool) $required, 'type' => $choices ? 'select' : (in_array($type, array('state', 'country'), true) ? 'text' : $type))
            + ($choices ? array('options' => $choices) : array())
            + ($conditional || in_array($key, array('state', 'postcode', 'city'), true) ? array('conditional' => 'destination') : array());
    }
}
