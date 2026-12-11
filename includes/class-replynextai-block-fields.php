<?php
if (!defined('ABSPATH')) exit;

/** Adapters may recognize extra presentation blocks, never waive native validation. */
interface ReplyNextAI_Block_Extension_Compatibility {
    public function supports_checkout_block($block_name);
}

final class ReplyNextAI_Block_Fields {
    public static function enabled() {
        return !defined('REPLYNEXTAI_BLOCK_DYNAMIC_FIELDS') || true === REPLYNEXTAI_BLOCK_DYNAMIC_FIELDS;
    }

    private static function clean($value, $limit) {
        return is_string($value) && strlen($value) <= $limit && '' !== trim($value) && !preg_match('/[\x00-\x1f<>:=]/', $value);
    }

    /** Only a strictly recognized subset of Woo's document conditions.
     * Unknown rules return null rather than being treated as false. */
    private static function country_condition($rule, $billing, $shipping, $scope) {
        if (is_bool($rule)) return $rule;
        if (!is_array($rule) || array_keys($rule) !== array('customer')) return null;
        $customer = $rule['customer'];
        if (!is_array($customer) || array_keys($customer) !== array('properties') || !is_array($customer['properties']) || count($customer['properties']) !== 1) return null;
        $address = array_key_first($customer['properties']);
        if (!in_array($address, array('billing_address', 'shipping_address', 'address'), true) || ('address' === $address && !$scope)) return null;
        $expr = $customer['properties'][$address];
        if (!is_array($expr) || array_keys($expr) !== array('properties') || !is_array($expr['properties']) || array_keys($expr['properties']) !== array('country')) return null;
        $condition = $expr['properties']['country'];
        if (!is_array($condition) || count($condition) !== 1) return null;
        $codes = array_keys($condition) === array('const') ? array($condition['const']) : ($condition['enum'] ?? null);
        if (!is_array($codes) || !$codes || count($codes) > 32) return null;
        foreach ($codes as $code) if (!is_string($code) || !preg_match('/^[A-Z]{2}$/D', $code)) return null;
        $country = 'shipping_address' === $address || ('address' === $address && 'shipping' === $scope) ? $shipping : $billing;
        return in_array($country, $codes, true);
    }

    public static function discover($registered, $billing = '', $shipping = '') {
        $result = array();
        foreach ($registered as $id => $field) {
            if (!is_string($id) || !preg_match('~^[A-Za-z0-9_-]{1,48}/[A-Za-z0-9_-]{1,48}$~D', $id) || !is_array($field)) return null;
            $label = $field['label'] ?? null;
            $type = $field['type'] ?? 'text';
            $required = $field['required'] ?? false;
            $location = $field['location'] ?? null;
            if (!self::clean($label, 75) || preg_match('/(?:password|card|otp|verification|cvv|security.code|token|pin.code)/i', $id . ' ' . $label)
                || !in_array($type, array('text', 'select', 'checkbox', 'date'), true) || !empty($field['validation'])
                || !empty(array_intersect(array_keys((array) ($field['attributes'] ?? array())), array('pattern', 'min', 'max', 'minlength', 'maxlength', 'readonly', 'disabled')))
                || !in_array($location, array('contact', 'order', 'address'), true)) return null;
            $options = array();
            if ('select' === $type) {
                foreach ($field['options'] ?? array() as $choice) {
                    if (!self::clean($choice['value'] ?? null, 80) || !self::clean($choice['label'] ?? null, 100)) return null;
                    $options[$choice['value']] = array('value' => $choice['value'], 'label' => $choice['label']);
                }
                if (!$options || count($options) > 20 || count($options) !== count($field['options'])) return null;
            }
            foreach ('address' === $location ? array('billing', 'shipping') : array('') as $scope) {
                $required_here = self::country_condition($required, $billing, $shipping, $scope);
                $hidden_here = self::country_condition($field['hidden'] ?? false, $billing, $shipping, $scope);
                if ($required_here === null || $hidden_here === null) return null;
                if ($hidden_here) continue;
                $key = $scope ? $scope . '~' . $id : $id;
                $result[] = array('id' => $key, 'required' => $required_here,
                    'label' => ($scope ? ucfirst($scope) . ' ' : '') . $label, 'type' => $type)
                    + ($options ? array('options' => array_values($options)) : array())
                    + (is_array($required) || is_array($field['hidden'] ?? false) ? array('conditional' => 'destination') : array());
            }
        }
        return $result;
    }

    public static function native_value($field, $value) {
        switch ($field['type'] ?? 'text') {
            case 'checkbox':
                if (!in_array($value, array('true', 'false'), true) || (!empty($field['required']) && 'false' === $value)) throw new RuntimeException();
                return 'true' === $value;
            case 'select':
                if (!in_array($value, array_column($field['options'], 'value'), true)) throw new RuntimeException();
                break;
            case 'date':
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) throw new RuntimeException();
                break;
        }
        return $value;
    }
}
