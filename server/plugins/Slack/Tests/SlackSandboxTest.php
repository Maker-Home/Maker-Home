<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Slack\EventProof;
use Plugins\Slack\SlackApi;
use Plugins\Slack\SlackTransport;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Slack plugin against a real workspace, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SLACK` set to a JSON object of the plugin's
 * settings (`settings`), for an app installed in a workspace kept for testing, and, where one is given,
 * the email address of an account there (`accountEmail`). It posts to the first channel the settings
 * name, which the app is a member of, and to that account; each message says it is a test. It is
 * skipped when nothing is set, and the cases about an account are skipped when no address is given.
 * A channel the app is not a member of is the workspace's `general`, by its name, or another named in
 * `outsideChannel`; Slack is not asked for a channel's id, since the plugin never asks for one.
 *
 * What it does not show, and a person reads in the channel: that no preview was unfurled, since Slack
 * unfurls after it answers. Slack over its rate limit is proven by the recorded answer alone, as the
 * vendor documents it (HTTP 429 with `Retry-After` in seconds), and the body of that answer is to
 * confirm.
 */
#[Group('sandbox')]
final class SlackSandboxTest extends TestCase
{
    /** A channel's id no workspace has. */
    private const string NO_SUCH_CHANNEL = 'C0000000000';

    /**
     * Its own test passes with the sandbox's settings and names the workspace.
     */
    public function test_its_own_test_passes_and_names_the_workspace(): void
    {
        $outcome = $this->transport()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertMatchesRegularExpression('/^Slack took the token, for the workspace (?!it names)\S/', $outcome->detail);
    }

    /**
     * A post to the channel is taken, and Slack shows every mark as typed, with nothing drawn as bold,
     * italic, struck, code, a link or a mention.
     */
    public function test_a_post_to_the_channel_is_taken_with_its_marks_shown_as_typed(): void
    {
        $http = (new Factory)->record();
        $words = 'This post is a test of the member system. Marks shown as typed: *not bold* _not italic_ ~not struck~ `not code` & <https://example.org|not a link> https://example.org';

        $sent = $this->transport($http)->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::place($this->channel()), 'A test', $words));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith($this->channel().':', $sent->outsideMessageId);
        $response = $http->recorded()->first()[1] ?? null;
        $this->assertInstanceOf(Response::class, $response);
        $answer = $response->json();
        $this->assertArrayNotHasKey('warning', $answer, 'Slack finds nothing to warn of in the call.');
        $message = $answer['message'];
        $this->assertSame([['type' => 'text', 'text' => "A test\n".$words]], $message['blocks'][0]['elements'][0]['elements'] ?? null, 'One plain run of text, as typed.');
        $this->assertArrayNotHasKey('attachments', $message);
    }

    /**
     * A message handed over twice is posted twice, since Slack takes no idempotency key: the plugin keeps
     * no answer of its own, and the core hands a message over once.
     */
    public function test_a_message_handed_over_twice_is_posted_twice_since_slack_takes_no_key(): void
    {
        $transport = $this->transport();
        $message = new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::place($this->channel()), null, 'This post is a test of the member system, handed over twice.');

        $first = $transport->send($message);
        $second = $transport->send($message);

        $this->assertInstanceOf(SentMessage::class, $first);
        $this->assertInstanceOf(SentMessage::class, $second);
        $this->assertNotSame($first->outsideMessageId, $second->outsideMessageId);
    }

    /**
     * A channel that does not exist is refused, so the core tries another channel.
     */
    public function test_a_channel_that_does_not_exist_is_refused(): void
    {
        $settings = [...$this->sandbox()['settings'], 'channels' => $this->channel().', '.self::NO_SUCH_CHANNEL];

        $sent = $this->transport(settings: $settings)->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::place(self::NO_SUCH_CHANNEL), null, 'This post is a test of the member system and is refused.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame([RefusalCode::NoWorkingChannel, 'Slack refused the message (channel_not_found).'], [$sent->code, $sent->devMessage]);
    }

    /**
     * A channel the app is not a member of is refused as the recorded answer has it, which the plugin
     * refuses as a channel that does not work.
     */
    public function test_a_channel_the_app_is_not_a_member_of_is_refused_as_recorded(): void
    {
        $answer = $this->app->make(SlackApi::class)->write('chat.postMessage', ['channel' => $this->sandbox()['outsideChannel'], 'text' => 'This post is a test of the member system and is refused.', 'unfurl_links' => false, 'unfurl_media' => false], (string) ($this->sandbox()['settings']['botToken'] ?? ''));

        $this->assertSame(['ok' => false, 'error' => 'not_in_channel'], $answer);
    }

    /**
     * The account is found by its address and sent a direct message.
     */
    public function test_the_account_is_found_by_its_address_and_sent_a_direct_message(): void
    {
        $transport = $this->transport();

        $account = $transport->accountFor($this->accountEmail());
        $this->assertIsString($account);
        $sent = $transport->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::person($account), 'A test', 'This message is a test of the member system, sent through Slack.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith('D', $sent->outsideMessageId);
    }

    /**
     * An address nobody in the workspace has is answered as not found.
     */
    public function test_an_address_nobody_has_is_not_found(): void
    {
        $this->accountEmail();

        $this->assertNull($this->transport()->accountFor('nobody-'.bin2hex(random_bytes(6)).'@example.org'));
    }

    /**
     * The plugin with the sandbox's settings, or those given, made as the registry makes it.
     *
     * @param  ?Factory  $http  The HTTP client; the application's when null.
     * @param  ?array<string, string>  $settings  The settings; the sandbox's when null.
     */
    private function transport(?Factory $http = null, ?array $settings = null): SlackTransport
    {
        return new SlackTransport(
            new PluginContext('Slack', new PluginSettings($settings ?? $this->sandbox()['settings']), new MemoryPluginStore),
            $http === null ? $this->app->make(SlackApi::class) : new SlackApi($http),
            new EventProof,
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }

    /**
     * The first channel the settings name.
     */
    private function channel(): string
    {
        return trim(explode(',', $this->sandbox()['settings']['channels'] ?? '')[0]);
    }

    /**
     * The address of an account in the workspace; the case is skipped when none is given.
     */
    private function accountEmail(): string
    {
        $email = $this->sandbox()['accountEmail'];
        if ($email === null) {
            $this->markTestSkipped('MH_SANDBOX_SLACK gives no account\'s address.');
        }

        return $email;
    }

    /**
     * The sandbox's settings, an account's address where one is given, and a channel the app is not a
     * member of; the test is skipped when no settings are given.
     *
     * @return array{settings: array<string, string>, accountEmail: ?string, outsideChannel: string}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.Slack');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_SLACK is not set to the sandbox\'s settings.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }
        $email = $sandbox['accountEmail'] ?? null;
        $outside = $sandbox['outsideChannel'] ?? null;

        return ['settings' => $settings, 'accountEmail' => is_string($email) && $email !== '' ? $email : null, 'outsideChannel' => is_string($outside) && $outside !== '' ? $outside : 'general'];
    }
}
