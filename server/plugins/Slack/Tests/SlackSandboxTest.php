<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Slack\EventProof;
use Plugins\Slack\SlackApi;
use Plugins\Slack\SlackChannels;
use Plugins\Slack\SlackTransport;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\RecordingMessageReplies;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Slack plugin against a real workspace, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SLACK` set to a JSON object of the plugin's
 * settings (`settings`: the bot token and the signing secret), for an app installed in a workspace kept
 * for testing, the id of a channel there the app is a member of (`channel`), and, where one is given,
 * the email address of an account there (`accountEmail`). It posts to that channel and to that account;
 * each message says it is a test. It is skipped when no settings are set, the cases that post to the
 * channel are skipped when no channel is given, and the cases about an account when no address is given.
 * `outsideChannel` is the id of a public channel the app is not a member of. A post there is taken, since
 * the app holds `chat:write.public`, and says it is a test; the case is skipped when none is given. A person
 * checks in that channel that the post is there, from the app, and that the app has not joined it.
 *
 * What it does not show, and a person reads in the channel: that no preview was unfurled, since Slack
 * unfurls after it answers, and whether Slack draws an address in a plain run of text as a link, which
 * is why the plugin sends an address as a link element. That Slack lets an app remove a member of a
 * public channel it did not create, or of a private one, is to confirm: the workspace kept for testing
 * has one channel, which the app created. Slack over its rate limit is proven by the recorded answer alone, as the
 * vendor documents it (HTTP 429 with `Retry-After` in seconds), and the body of that answer is to
 * confirm.
 *
 * The cases of a channel's description each read the description first and write it back at their end,
 * whatever happened. What a person checks in each:
 * (a) `Tom & Jerry <b> > c` written, read, written back and read again is equal each time, and the Slack
 * client shows the description exactly so, which confirms that a description is escaped as a message's
 * text is;
 * (b) an empty description written to a channel that has none is read back empty;
 * (c) after a write and its putting back, the channel shows the line Slack posts at each change of a
 * description, looked for by eye, since the app holds no scope to read a channel's messages;
 * (d) 250 characters of two-byte letters and 250 of emoji are taken, and 251 are refused, which
 * confirms how Slack counts the characters of a description;
 * (e) what `conversations.setPurpose` answers as `purpose` equals what `conversations.info` then
 * answers, which the plugin does not depend on.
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
     * italic, struck, code or a mention; a typed `<address|label>` is text, and a whole address is a link
     * element that shows the address.
     */
    public function test_a_post_to_the_channel_is_taken_with_its_marks_shown_as_typed(): void
    {
        $http = (new Factory)->record();
        $words = 'This post is a test of the member system. Marks shown as typed: *not bold* _not italic_ ~not struck~ `not code` & <https://example.org|not a link> https://example.org';

        $sent = $this->transport($http)->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::destination($this->channel()), 'A test', $words));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith($this->channel().':', $sent->externalId);
        $response = $http->recorded()->first()[1] ?? null;
        $this->assertInstanceOf(Response::class, $response);
        $answer = $response->json();
        $this->assertArrayNotHasKey('warning', $answer, 'Slack finds nothing to warn of in the call.');
        $message = $answer['message'];
        $this->assertSame([['type' => 'text', 'text' => "A test\n".substr($words, 0, -strlen('https://example.org'))], ['type' => 'link', 'url' => 'https://example.org', 'text' => 'https://example.org']], $message['blocks'][0]['elements'][0]['elements'] ?? null, 'A plain run of text as typed, then the address as a link.');
        $this->assertArrayNotHasKey('attachments', $message);
    }

    /**
     * A message handed over twice is posted twice, since Slack takes no idempotency key: the plugin keeps
     * no answer of its own, and the core hands a message over once.
     */
    public function test_a_message_handed_over_twice_is_posted_twice_since_slack_takes_no_key(): void
    {
        $transport = $this->transport();
        $message = new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::destination($this->channel()), null, 'This post is a test of the member system, handed over twice.');

        $first = $transport->send($message);
        $second = $transport->send($message);

        $this->assertInstanceOf(SentMessage::class, $first);
        $this->assertInstanceOf(SentMessage::class, $second);
        $this->assertNotSame($first->externalId, $second->externalId);
    }

    /**
     * A channel that does not exist is refused, so the core tries another channel.
     */
    public function test_a_channel_that_does_not_exist_is_refused(): void
    {
        $sent = $this->transport()->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::destination(self::NO_SUCH_CHANNEL), null, 'This post is a test of the member system and is refused.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame([RefusalCode::ChannelUnsupported, 'Slack refused the message (channel_not_found).'], [$sent->code, $sent->devMessage]);
    }

    /**
     * A post to a public channel the app is not a member of is taken, by `chat:write.public`, and the
     * message says it is a test.
     */
    public function test_a_post_to_a_public_channel_the_app_is_not_in_is_taken(): void
    {
        $outside = $this->sandbox()['outsideChannel'];
        if ($outside === null) {
            $this->markTestSkipped('MH_SANDBOX_SLACK gives no public channel the app is not in.');
        }
        $http = (new Factory)->record();

        $sent = $this->transport($http)->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::destination($outside), null, 'This post is a test of the member system, to a public channel the app is not in.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith($outside.':', $sent->externalId);
        $response = $http->recorded()->first()[1] ?? null;
        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('is a test', (string) ($response->json()['message']['text'] ?? ''));
    }

    /**
     * The account is found by its address and sent a direct message.
     */
    public function test_the_account_is_found_by_its_address_and_sent_a_direct_message(): void
    {
        $transport = $this->transport();

        $account = $transport->findAccountByEmail($this->accountEmail());
        $this->assertIsString($account);
        $sent = $transport->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Chat, MessageRecipient::person($account), 'A test', 'This message is a test of the member system, sent through Slack.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith('D', $sent->externalId);
    }

    /**
     * An address nobody in the workspace has is answered as not found.
     */
    public function test_an_address_nobody_has_is_not_found(): void
    {
        $this->accountEmail();

        $this->assertNull($this->transport()->findAccountByEmail('nobody-'.bin2hex(random_bytes(6)).'@example.org'));
    }

    /**
     * The channel the settings name is listed as one the plugin keeps, and the workspace's general
     * channel is not.
     */
    public function test_the_channel_is_listed_and_the_general_channel_is_not(): void
    {
        $transport = $this->transport();
        $listed = [];
        $ids = [];
        $cursor = null;
        do {
            $page = $transport->listChatChannels($cursor);
            $this->assertInstanceOf(MessageDestinationPage::class, $page);
            foreach ($page->destinations as $place) {
                $listed[] = $place->name;
                $ids[] = $place->id;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $this->assertContains($this->channel(), $ids);
        $this->assertNotContains('general', $listed);
    }

    /**
     * The app removes the account from the channel and adds it back, as a bot: Slack lets the app,
     * which created the channel and so manages it, remove a member of a public channel.
     */
    public function test_the_app_removes_the_account_from_the_channel_and_adds_it_back(): void
    {
        $transport = $this->transport();
        $account = $transport->findAccountByEmail($this->accountEmail());
        $this->assertIsString($account);
        $this->assertSame(ChatChannelMemberChange::Done, $transport->joinChatChannel($this->channel()));
        $added = $transport->addMembers($this->channel(), [$account]);
        $this->assertInstanceOf(ChatChannelMembersAdded::class, $added);
        $this->assertSame([[$account], []], [$added->added, $added->notAllowed], 'An account already in the channel is added.');

        $removed = $transport->removeMember($this->channel(), $account);
        $again = $transport->removeMember($this->channel(), $account);
        $membersWithout = $this->members($transport);
        $back = $transport->addMembers($this->channel(), [$account]);
        $membersWith = $this->members($transport);

        $this->assertSame([ChatChannelMemberChange::Done, ChatChannelMemberChange::Done], [$removed, $again], 'An account no longer in the channel is removed all the same.');
        $this->assertNotContains($account, $membersWithout);
        $this->assertInstanceOf(ChatChannelMembersAdded::class, $back);
        $this->assertSame([[$account], []], [$back->added, $back->notAllowed]);
        $this->assertContains($account, $membersWith);
    }

    /**
     * (a) A description of marks is written, read and written back, equal each time.
     */
    public function test_a_description_of_marks_is_written_and_read_back_as_typed(): void
    {
        $this->withDescriptionPutBack(function (SlackTransport $transport): void {
            $written = $transport->setDescription($this->channel(), 'Tom & Jerry <b> > c');
            $read = $transport->getDescription($this->channel());
            $again = $transport->setDescription($this->channel(), is_string($read) ? $read : '');
            $readAgain = $transport->getDescription($this->channel());

            $this->assertSame(['Tom & Jerry <b> > c', 'Tom & Jerry <b> > c', 'Tom & Jerry <b> > c', 'Tom & Jerry <b> > c'], [$written, $read, $again, $readAgain]);
        });
    }

    /**
     * (b) An empty description is written to a channel that has none, and read back empty.
     */
    public function test_an_empty_description_is_written_and_read_back_empty(): void
    {
        $this->withDescriptionPutBack(function (SlackTransport $transport): void {
            $cleared = $transport->setDescription($this->channel(), '');
            $written = $transport->setDescription($this->channel(), '');
            $read = $transport->getDescription($this->channel());

            $this->assertSame(['', '', ''], [$cleared, $written, $read]);
        });
    }

    /**
     * (c) A description is written and put back; a person then looks in the channel for the line Slack
     * posts at each change.
     */
    public function test_a_description_is_written_and_put_back_for_a_person_to_see_the_line_slack_posts(): void
    {
        $this->withDescriptionPutBack(function (SlackTransport $transport): void {
            $text = 'This description is a test of the member system.';

            $this->assertSame($text, $transport->setDescription($this->channel(), $text));
        });
    }

    /**
     * (d) 250 characters of two-byte letters and of emoji are taken, and 251 are refused.
     */
    public function test_250_characters_are_taken_and_251_are_refused(): void
    {
        $this->withDescriptionPutBack(function (SlackTransport $transport): void {
            $letters = str_repeat('é', SlackChannels::PURPOSE_MOST);
            $emoji = str_repeat("\u{1F600}", SlackChannels::PURPOSE_MOST);

            $this->assertSame($letters, $transport->setDescription($this->channel(), $letters));
            $this->assertSame($emoji, $transport->setDescription($this->channel(), $emoji));
            $refused = $transport->setDescription($this->channel(), $letters.'é');

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::ChannelUnsupported, $refused->code);
        });
    }

    /**
     * (e) What setPurpose answers as the description equals what conversations.info then answers.
     */
    public function test_what_set_purpose_answers_equals_what_info_then_answers(): void
    {
        $this->withDescriptionPutBack(function (): void {
            $api = $this->app->make(SlackApi::class);
            $token = (string) ($this->sandbox()['settings']['botToken'] ?? '');

            $set = $api->write('conversations.setPurpose', ['channel' => $this->channel(), 'purpose' => 'This description is a test of the member system &amp; its plugin.'], $token);
            $info = $api->read('conversations.info', ['channel' => $this->channel()], $token);

            $this->assertIsArray($set);
            $this->assertIsArray($info);
            $this->assertTrue($set['ok'] ?? null);
            $this->assertSame($info['channel']['purpose']['value'] ?? null, $set['purpose'] ?? null);
        });
    }

    /**
     * Run a case on the channel's description, read first and written back at the end, whatever happened.
     *
     * @param  \Closure(SlackTransport): void  $case  The case, given the plugin.
     */
    private function withDescriptionPutBack(\Closure $case): void
    {
        $transport = $this->transport();
        $before = $transport->getDescription($this->channel());
        $this->assertIsString($before, 'The channel\'s description is read first.');
        try {
            $case($transport);
        } finally {
            $transport->setDescription($this->channel(), $before);
        }
    }

    /**
     * Every member of the channel the settings name.
     *
     * @param  SlackTransport  $transport  The plugin.
     * @return list<string>
     */
    private function members(SlackTransport $transport): array
    {
        $members = [];
        $cursor = null;
        do {
            $page = $transport->listMembers($this->channel(), $cursor);
            $this->assertInstanceOf(ChatChannelMemberPage::class, $page);
            $members = [...$members, ...$page->accounts];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $members;
    }

    /**
     * The plugin with the sandbox's settings, or those given, made as the registry makes it.
     *
     * @param  ?Factory  $http  The HTTP client; the application's when null.
     * @param  ?array<string, string>  $settings  The settings; the sandbox's when null.
     */
    private function transport(?Factory $http = null, ?array $settings = null): SlackTransport
    {
        $context = new PluginContext('Slack', new PluginSettings($settings ?? $this->sandbox()['settings']), new MemoryPluginStore);
        $api = $http === null ? $this->app->make(SlackApi::class) : new SlackApi($http);

        return new SlackTransport(
            $context,
            $api,
            new EventProof,
            new SlackChannels($api),
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
            new RecordingMessageReplies,
        );
    }

    /**
     * The id of the channel the app is a member of; the case is skipped when none is given.
     */
    private function channel(): string
    {
        $channel = $this->sandbox()['channel'];
        if ($channel === null) {
            $this->markTestSkipped('MH_SANDBOX_SLACK gives no channel to post to.');
        }

        return $channel;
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
     * The sandbox's settings, and the channel to post to, an account's address and a public channel the app
     * is not a member of, where each is given; the test is skipped when no settings are given.
     *
     * @return array{settings: array<string, string>, channel: ?string, accountEmail: ?string, outsideChannel: ?string}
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
        $channel = $sandbox['channel'] ?? null;
        $email = $sandbox['accountEmail'] ?? null;
        $outside = $sandbox['outsideChannel'] ?? null;

        return ['settings' => $settings, 'channel' => is_string($channel) && $channel !== '' ? $channel : null, 'accountEmail' => is_string($email) && $email !== '' ? $email : null, 'outsideChannel' => is_string($outside) && $outside !== '' ? $outside : null];
    }
}
