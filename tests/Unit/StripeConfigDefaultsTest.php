<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class StripeConfigDefaultsTest extends TestCase
{
    public function test_stripe_redirect_config_has_non_null_defaults(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/stripe.php';

        $this->assertSame('/credits', $config['success_url']);
        $this->assertSame('/credits', $config['cancel_url']);
        $this->assertSame('/plans', $config['success_url_subscription']);
        $this->assertSame('/plans', $config['cancel_url_subscription']);

        // Absolute override keys referenced by TopUpService / SubscriptionService.
        $this->assertArrayHasKey('success_url_absolute', $config);
        $this->assertArrayHasKey('cancel_url_absolute', $config);
        // M-A: subscription checkout must use its own absolute overrides, not the top-up ones.
        $this->assertArrayHasKey('success_url_absolute_subscription', $config);
        $this->assertArrayHasKey('cancel_url_absolute_subscription', $config);

        $this->assertNotEmpty($config['base_url']);
    }
}
