<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Support\Hooks\HookSecretOfKey;
use App\Support\Hooks\WebhookSignature;
use App\Support\IntegrationKeys\KeyText;
use PHPUnit\Framework\TestCase;

/**
 * The secret of a piece of hardware's own subscription, worked out from its key (docs/design.md HW-7), against
 * the fixture the reference reader's tests read too, `tests/Fixtures/hardwareHook/hook.json`: the secret a
 * third tool worked out from the same key, and a delivery signed with it, byte for byte.
 */
final class HookSecretOfKeyTest extends TestCase
{
    public function test_the_secret_is_the_one_a_third_tool_works_out_and_signs_the_fixtures_delivery(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/hardwareHook/hook.json'), true, 4, JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $key = KeyText::parse((string) $fixture['key']);
        $this->assertNotNull($key);

        $secret = HookSecretOfKey::of($key);

        $this->assertSame($fixture['secretByThirdTool'], $secret);
        $this->assertSame($fixture['signature'], WebhookSignature::sign($secret, (string) $fixture['timestamp'], (string) $fixture['body']));
        $other = KeyText::parse(substr((string) $fixture['key'], 0, -1).'X');
        $this->assertNotNull($other);
        $this->assertNotSame($secret, HookSecretOfKey::of($other), 'Another key has another secret.');
    }
}
