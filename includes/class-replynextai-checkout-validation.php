<?php
if (!defined('ABSPATH')) exit;

/** Inspect registrations without running callbacks or exporting paths/code. */
final class ReplyNextAI_Checkout_Validation {
    private static function paypal_checkout_callback($reflection) {
        // PayPal Payments 4.2.3: this exact closure calls the payment-method
        // scoped reCAPTCHA validator. Never generalize to the plugin slug.
        $file = $reflection->getFileName();
        if (!$file || !is_readable($file) ||
            !str_ends_with(str_replace('\\', '/', $file), '/woocommerce-paypal-payments/modules/ppcp-fraud-protection/src/FraudProtectionModule.php')) return false;
        $validator = dirname($file) . '/Recaptcha/Recaptcha.php';
        if (!is_readable($validator)) return false;
        $reviewed = array(
            '631476bdd12466476a777260ed09447f605113fa095f20023fb4fcaaca3948c7' => array(142, 147, 'e919a587cbf387d5653ea0269c4b69a5df090455728e9e6141444e5b781ff43e'),
            '99ad771c5c0213cec49c20389770cbebbf010551ee1da3e96d11f5d51786e5ee' => array(104, 108, 'ed312824a438d7b2d1593d1bfa36ff367d9512bd4dd8e715012f45d7f9b74f7d'),
        );
        $match = $reviewed[hash_file('sha256', $file)] ?? null;
        return $match && $match[0] === $reflection->getStartLine() && $match[1] === $reflection->getEndLine() &&
            hash_file('sha256', $validator) === $match[2];
    }

    public static function blockers($payment = 'cod', &$applicable = null) {
        $applicable = array();
        $hook = 'woocommerce_checkout_process';
        if (!function_exists('has_action') || false === has_action($hook)) return array();
        global $wp_filter;
        $callbacks = $wp_filter[$hook]->callbacks ?? array();
        $blockers = array();
        foreach ($callbacks as $group) foreach ($group as $entry) {
            $callback = $entry['function'] ?? null;
            $file = '';
            $name = 'unknown callback';
            try {
                if (is_array($callback)) {
                    $class = is_object($callback[0]) ? get_class($callback[0]) : $callback[0];
                    $reflection = new ReflectionMethod($class, $callback[1]);
                    $name = $class . '::' . $callback[1];
                } elseif ($callback instanceof Closure || is_string($callback) && false === strpos($callback, '::')) {
                    $reflection = new ReflectionFunction($callback);
                    $name = $callback instanceof Closure ? 'closure' : $reflection->getName();
                } elseif (is_object($callback) || is_string($callback) && false !== strpos($callback, '::')) {
                    list($class, $method) = is_object($callback) ? array(get_class($callback), '__invoke') : explode('::', $callback, 2);
                    $reflection = new ReflectionMethod($class, $method);
                    $name = $class . '::' . $method;
                } else throw new RuntimeException();
                $file = $reflection->getFileName() ?: '';
                if ('cod' === $payment && $callback instanceof Closure && self::paypal_checkout_callback($reflection)) {
                    $applicable[] = $callback;
                    continue;
                }
                // WordPress's literal return helpers have no side effects;
                // action dispatch discards their return value.
                if (is_string($callback) && defined('WPINC') && realpath($file) === realpath(ABSPATH . WPINC . '/functions.php') && is_file($file) &&
                    in_array($name, array('__return_true', '__return_false', '__return_zero', '__return_empty_array', '__return_null', '__return_empty_string'), true)) continue;
            } catch (Throwable $ignored) { /* Unknown remains blocking. */ }
            $component = 'unknown';
            $path = str_replace('\\', '/', $file);
            if (preg_match('~/(plugins|mu-plugins|themes)/([a-zA-Z0-9._-]{1,80})(?:/|$)~', $path, $parts)) $component = $parts[1] . '/' . $parts[2];
            if (!preg_match('/^[a-zA-Z0-9_ :\\\\-]{1,120}$/D', $name)) $name = 'unknown callback';
            $blockers[] = array('hook' => $hook, 'component' => $component, 'callback' => $name);
            if (count($blockers) >= 12) return $blockers;
        }
        return $callbacks ? $blockers : array(array('hook' => $hook, 'component' => 'unknown', 'callback' => 'unknown callback'));
    }

    public static function validate($payment) {
        if (self::blockers($payment, $callbacks)) return false;
        // Use the confirmed gateway, not public request fields. No CAPTCHA
        // token is forged or collected. A provider error remains blocking.
        $saved = $_POST;
        try {
            $_POST = array('payment_method' => $payment);
            foreach ($callbacks as $callback) $callback();
            return true;
        } finally { $_POST = $saved; }
    }
}
