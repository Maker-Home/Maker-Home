<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Support\Hooks\WebhookSignature;
use PHPUnit\Framework\TestCase;

/**
 * The signature of a delivery (docs/design.md INT-8): HMAC-SHA-256 of the time, a full stop and the body,
 * in lowercase hexadecimal, which verifies with its secret and with nothing else.
 */
final class WebhookSignatureTest extends TestCase
{
    public function test_a_signature_is_the_hmac_of_the_time_a_full_stop_and_the_body(): void
    {
        $time = gmdate(WebhookSignature::TIMESTAMP_FORMAT);
        $signature = WebhookSignature::sign('secret-one', $time, '{"id":"x"}');

        $this->assertSame(hash_hmac('sha256', $time.'.{"id":"x"}', 'secret-one'), $signature);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature);
    }

    public function test_it_verifies_with_its_secret_time_and_body_and_with_no_other(): void
    {
        $time = gmdate(WebhookSignature::TIMESTAMP_FORMAT);
        $later = gmdate(WebhookSignature::TIMESTAMP_FORMAT, time() + 1);
        $signature = WebhookSignature::sign('secret-one', $time, '{"id":"x"}');

        $this->assertTrue(WebhookSignature::verify('secret-one', $time, '{"id":"x"}', $signature));
        $this->assertFalse(WebhookSignature::verify('secret-two', $time, '{"id":"x"}', $signature));
        $this->assertFalse(WebhookSignature::verify('secret-one', $later, '{"id":"x"}', $signature));
        $this->assertFalse(WebhookSignature::verify('secret-one', $time, '{"id":"y"}', $signature));
        $this->assertFalse(WebhookSignature::verify('secret-one', $time, '{"id":"x"}', strtoupper($signature)));
    }
}
