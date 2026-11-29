<?php

$source = file_get_contents(__DIR__ . '/../includes/class-replynextai-plugin.php');

function expect_source($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

expect_source(false !== strpos($source, '$widget = $this->request_ai_widget($candidate);'), 'test connection provisions a widget after authentication');
expect_source(false !== strpos($source, "\$candidate['connection_widget_id'] = \$widget['widget_id'];"), 'successful verification saves the opaque widget ID with the connection');
expect_source(false !== strpos($source, "if (isset(\$widget['notice'])) return \$widget['notice'];"), 'provisioning failure blocks connection success');
expect_source(false !== strpos($source, "'widget_error'"), 'provisioning failures surface a sanitized connection notice');
expect_source(false !== strpos($source, "'WORDPRESS_WIDGET_REVOKED'"), 'reported revoked widget registrations fail closed');
expect_source(false !== strpos($source, "if (!\$widget_id) \$widget_id = \$this->provision_widget(\$config);"), 'frontend recovery provisioning remains available');
expect_source(false !== strpos($source, "if ('1' === \$o['ai_enabled'] && '1' === \$o['ai_sitewide']) \$this->enqueue_ai(\$o);"), 'AI chat remains separately gated by existing display settings');
expect_source(false !== strpos($source, "'widgetId' => \$widget_id"), 'frontend configuration carries the opaque widget ID');
expect_source(false === strpos($source, 'data-company-id'), 'no browser company ID authority is emitted');
expect_source(false !== strpos($source, "\$this->field('server_url'"), 'AI Website Chat settings expose the configured server URL');
expect_source(false !== strpos($source, 'id="rn-ai-token" type="password"'), 'AI Website Chat settings expose the secure connection token field');
expect_source(false === strpos($source, "\$this->field('company_id'"), 'Company ID is no longer a merchant-facing AI Website Chat setting');
expect_source(false !== strpos($source, '$this->verified_connection[$key] ?? $current[$key]'), 'Company mapping is preserved internally and is not writable through settings forms');
expect_source(false === strpos($source, 'id="rn-ai-test-form"'), 'Test & Connect submits the form containing the token');
expect_source(3 === substr_count($source, 'form="rn-ai-display-form"'), 'all three display toggles submit independently of credentials');
expect_source(false === strpos($source, 'esc_attr($o[\'api_token\'])'), 'saved token is not rendered into admin HTML');
expect_source(false === strpos($source, 'replynextai-help'), 'redundant Help admin page is not registered');
expect_source(false !== strpos($source, "add_shortcode('replynextai_chat'"), 'AI shortcode still works without the Help admin page');
expect_source(false !== strpos($source, "add_shortcode('replynextai_whatsapp'"), 'contact shortcode still works without the Help admin page');

echo "PASS: WordPress connection provisioning lifecycle source checks\n";
