<?php

declare(strict_types=1);

namespace Providers\Slack\Tests;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Providers\Slack\EventProof;
use Providers\Slack\SlackApi;
use Providers\Slack\SlackTransport;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Slack provider against a real workspace, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SLACK` set to a JSON object of the provider's
 * settings (`settings`), for an app installed in a workspace kept for testing, and the email address of an
 * account there (`accountEmail`). It posts to the first channel the settings name, and to that account.
 * Skipped when it is not set.
 */
#[Group('sandbox')]
final class SlackSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->transport()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * The account is found by its address and sent a direct message.
     */
    public function test_the_account_is_found_by_its_address_and_sent_a_direct_message(): void
    {
        $transport = $this->transport();

        $account = $transport->accountFor($this->sandbox()['accountEmail']);
        $this->assertIsString($account);
        $sent = $transport->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::person($account), 'A sandbox message', 'This message checks that the provider sends through Slack.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
    }

    /**
     * A post reaches the first channel the settings name.
     */
    public function test_a_post_reaches_the_first_channel_the_settings_name(): void
    {
        $channels = explode(',', $this->sandbox()['settings']['channels'] ?? '');

        $sent = $this->transport()->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::place(trim($channels[0])), null, 'This post checks that the provider posts to a channel.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
    }

    /**
     * The provider with the sandbox's settings, made as the registry makes it.
     */
    private function transport(): SlackTransport
    {
        return new SlackTransport(
            new ProviderContext('Slack', new ProviderSettings($this->sandbox()['settings']), new MemoryProviderStore),
            $this->app->make(SlackApi::class),
            new EventProof,
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }

    /**
     * The sandbox's settings and an account's address; the test is skipped when none is given.
     *
     * @return array{settings: array<string, string>, accountEmail: string}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.Slack');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ! is_string($sandbox['accountEmail'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_SLACK is not set to the sandbox\'s settings and an account\'s address.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        return ['settings' => $settings, 'accountEmail' => $sandbox['accountEmail']];
    }
}
