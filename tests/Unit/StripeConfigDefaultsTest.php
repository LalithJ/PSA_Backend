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

        // Stripe subscriptions are retired (plans are JVZoo only): the
        // *_subscription redirect keys must not come back.
        $this->assertArrayNotHasKey('success_url_subscription', $config);
        $this->assertArrayNotHasKey('cancel_url_subscription', $config);
        $this->assertArrayNotHasKey('success_url_absolute_subscription', $config);
        $this->assertArrayNotHasKey('cancel_url_absolute_subscription', $config);

        // Absolute override keys referenced by TopUpService.
        $this->assertArrayHasKey('success_url_absolute', $config);
        $this->assertArrayHasKey('cancel_url_absolute', $config);

        $this->assertNotEmpty($config['base_url']);
    }
}
