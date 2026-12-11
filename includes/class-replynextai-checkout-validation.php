<?php
if (!defined('ABSPATH')) exit;

/** Inspect registrations without running callbacks or exporting paths/code. */
final class ReplyNextAI_Checkout_Validation {
    public static function blockers() {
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
}
