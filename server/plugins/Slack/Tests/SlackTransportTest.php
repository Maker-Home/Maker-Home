<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Plugins\Slack\SlackSettings;
use Tests\Support\Integrations\Conformance\MessageTransportInterfaceConformance;

/**
 * Chat through Slack (docs/design.md MSG-1, SLK-1, SLK-2, SLK-7, SLK-11) passes the `messageTransportInterface`
 * conformance suite with the abilities its manifest declares, and posts as Slack's reference documents
 * chat.postMessage: a direct message to an account by its id, a post to a channel its settings name and
 * no other, the text escaped, with the bot token in the settings and nothing taken from anywhere else.
 */
final class SlackTransportTest extends MessageTransportInterfaceConformance
{
    /** The plugin's world, fresh for each test. */
    private SlackHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SlackHarness;
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function transport(): MessageTransportInterface
    {
        return $this->harness->transport();
    }

    /**
     * The abilities of its capability that its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return array_values(array_filter(self::manifest()->abilities, static fn (mixed $ability): bool => $ability instanceof MessageTransportAbility));
    }

    /**
     * An account's id.
     *
     * @param  MessageChannel  $channel  The channel, which is chat.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return RecordedSlack::ACCOUNT;
    }

    /**
     * The email address of an account in the workspace.
     */
    #[\Override]
    protected function accountEmail(): string
    {
        return RecordedSlack::ACCOUNT_EMAIL;
    }

    /**
     * A channel the settings name.
     */
    #[\Override]
    protected function destination(): string
    {
        return RecordedSlack::CHANNEL;
    }

    /**
     * Its manifest fits the contracts and says it carries chat to a person and a channel.
     */
    public function test_its_manifest_fits_the_contracts_and_says_it_carries_chat_to_a_person_and_a_channel(): void
    {
        $manifest = self::manifest();

        $this->assertNull(PluginFolders::unfit($manifest));
        $this->assertSame(Capability::MessageTransportInterface, $manifest->capability);
        $this->assertSame([MessageTransportAbility::CarriesChat, MessageTransportAbility::PostsToDestinations, MessageTransportAbility::FindsAccountByEmail, MessageTransportAbility::ManagesChatChannelMembers, MessageTransportAbility::ManagesChatChannelDescriptions, MessageTransportAbility::ReceivesReplies], $this->abilities());
        $this->assertTrue($manifest->declares(WebhookReceiverAbility::RespondsWithBody));
        $this->assertNotNull($manifest->webhookContractVersion);
        $this->assertTrue($manifest->setting('botToken')?->secret);
        $this->assertTrue($manifest->setting('signingSecret')?->secret);
        $this->assertFalse($manifest->setting('channels')?->secret);
    }

    /**
     * A direct message is posted to the account with the token and answered with Slack's id.
     */
    public function test_a_direct_message_is_posted_to_the_account_with_the_token_and_answered_with_slack_s_id(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-1', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), 'Your renewal', 'Plain words.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertSame('D0123ABCDE:1800000000.000001', $sent->externalId);
        $this->assertSame(1800000000, $sent->sentAt->getTimestamp());
        $posts = $this->harness->slack->requestsTo('chat.postMessage');
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]->hasHeader('Authorization', 'Bearer '.RecordedSlack::TOKEN));
        $this->assertSame(['channel' => RecordedSlack::ACCOUNT, 'text' => "Your renewal\nPlain words.", 'blocks' => self::shown("Your renewal\nPlain words."), 'unfurl_links' => false, 'unfurl_media' => false], $posts[0]->data());
    }

    /**
     * A post to a channel the settings name goes to that channel.
     */
    public function test_a_post_to_a_channel_the_settings_name_goes_to_that_channel(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-2', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), null, 'The workshop opens at six.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertSame(RecordedSlack::CHANNEL.':1800000000.000001', $sent->externalId);
        $this->assertSame('The workshop opens at six.', $this->harness->slack->requestsTo('chat.postMessage')[0]->data()['text']);
    }

    /**
     * A channel the settings do not name is refused without calling Slack.
     */
    public function test_a_channel_the_settings_do_not_name_is_refused_without_calling_slack(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-3', MessageChannel::Chat, MessageRecipient::destination('C5555OTHERX'), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame(RefusalCode::ChannelUnsupported, $sent->code);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * What is shown is one plain run of rich text holding the subject and the text as written, which
     * Slack draws with no formatting or mention, since it reads the `text` as markup even with
     * `mrkdwn` off; the words a notification shows have a mention of everyone and a link escaped.
     */
    public function test_marks_mentions_and_links_are_shown_as_written_and_escaped_in_the_notification(): void
    {
        $subject = 'A & <!here> *2*3*';
        $text = 'Hello <!channel> and <https://example.org|here>, *not bold* & _not italic_ in C_programming_101, ~not struck~ and `not code`.';
        $this->harness->transport()->send(new OutgoingMessage('message-4', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), $subject, $text));

        $posted = $this->harness->slack->requestsTo('chat.postMessage')[0]->data();
        $this->assertSame(self::shown($subject."\n".$text), $posted['blocks'], 'The subject is a line of its own, and every character shows as written.');
        $this->assertSame("A &amp; &lt;!here&gt; *2*3*\nHello &lt;!channel&gt; and &lt;https://example.org|here&gt;, *not bold* &amp; _not italic_ in C_programming_101, ~not struck~ and `not code`.", $posted['text']);
        $this->assertArrayNotHasKey('mrkdwn', $posted, 'Slack does not heed it for the text, so it is not sent.');
        $this->assertFalse($posted['unfurl_links']);
        $this->assertFalse($posted['unfurl_media']);
    }

    /**
     * A word that is a whole https address is drawn as a link that shows the address, between plain runs
     * of the words as written; an address in Slack's own form with a label, one of plain HTTP and one
     * inside other characters stay text.
     */
    public function test_a_whole_https_address_is_a_link_showing_the_address_and_other_forms_stay_text(): void
    {
        $text = "3 waiting. https://frontend.example.org/admin/taskLists/7?view=all\nSee <https://example.org|here>, http://example.org and (https://example.org/x) or https:// alone.";
        $this->harness->transport()->send(new OutgoingMessage('message-link', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), 'Task list', $text));

        $posted = $this->harness->slack->requestsTo('chat.postMessage')[0]->data();
        $this->assertSame([['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => [
            ['type' => 'text', 'text' => "Task list\n3 waiting. "],
            ['type' => 'link', 'url' => 'https://frontend.example.org/admin/taskLists/7?view=all', 'text' => 'https://frontend.example.org/admin/taskLists/7?view=all'],
            ['type' => 'text', 'text' => "\nSee <https://example.org|here>, http://example.org and (https://example.org/x) or https:// alone."],
        ]]]]], $posted['blocks']);
        $this->assertStringContainsString('https://frontend.example.org/admin/taskLists/7?view=all', $posted['text']);
    }

    /**
     * A message that ends in an address ends in its link, with no empty run after it.
     */
    public function test_a_message_that_ends_in_an_address_ends_in_its_link(): void
    {
        $this->harness->transport()->send(new OutgoingMessage('message-link-end', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), null, 'https://example.org/a'));

        $elements = $this->harness->slack->requestsTo('chat.postMessage')[0]->data()['blocks'][0]['elements'][0]['elements'];
        $this->assertSame([['type' => 'link', 'url' => 'https://example.org/a', 'text' => 'https://example.org/a']], $elements);
    }

    /**
     * Text the core already escaped would show its escapes, so text arrives here as written: it is shown
     * as written and escaped once for the notification.
     */
    public function test_text_is_escaped_once(): void
    {
        $this->harness->transport()->send(new OutgoingMessage('message-escaped-once', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), null, 'Fish &amp; chips'));

        $posted = $this->harness->slack->requestsTo('chat.postMessage')[0]->data();
        $this->assertSame('Fish &amp;amp; chips', $posted['text'], 'An ampersand written by a person shows as written.');
        $this->assertSame(self::shown('Fish &amp; chips'), $posted['blocks']);
    }

    /**
     * Blocks Slack finds too long or not of its form refuse the message, so the core tries another channel.
     */
    public function test_blocks_slack_refuses_have_no_working_channel(): void
    {
        $this->harness->slack->postError = 'msg_blocks_too_long';

        $sent = $this->harness->transport()->send(new OutgoingMessage('message-blocks', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame([RefusalCode::ChannelUnsupported, 'Slack refused the message (msg_blocks_too_long).'], [$sent->code, $sent->devMessage]);
    }

    /**
     * The plugin keeps no answer of its own: the core records it and hands a message over once.
     */
    public function test_it_keeps_no_answer_of_its_own(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-5', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), null, 'Words.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertNull($this->harness->store->get('sent:message-5'), 'Nothing is written to the plugin\'s store.');
    }

    /**
     * Another channel and an address that is no account's id have no working channel.
     */
    public function test_another_channel_and_an_address_that_is_no_account_s_id_have_no_working_channel(): void
    {
        $transport = $this->harness->transport();

        $email = $transport->send(new OutgoingMessage('message-6', MessageChannel::Email, MessageRecipient::person('member@example.org'), null, 'Words.'));
        $address = $transport->send(new OutgoingMessage('message-7', MessageChannel::Chat, MessageRecipient::person('member@example.org'), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $email);
        $this->assertSame(RefusalCode::ChannelUnsupported, $email->code);
        $this->assertInstanceOf(Refusal::class, $address);
        $this->assertSame(RefusalCode::ChannelUnsupported, $address->code);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * An account or a channel Slack refuses has no working channel.
     */
    public function test_an_account_or_a_channel_slack_refuses_has_no_working_channel(): void
    {
        $transport = $this->harness->transport();

        $unknown = $transport->send(new OutgoingMessage('message-8', MessageChannel::Chat, MessageRecipient::person('U0000NOBODY'), null, 'Words.'));
        $notMember = $transport->send(new OutgoingMessage('message-9', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::OTHER_CHANNEL), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame([RefusalCode::ChannelUnsupported, 'Slack refused the message (channel_not_found).'], [$unknown->code, $unknown->devMessage]);
        $this->assertInstanceOf(Refusal::class, $notMember);
        $this->assertSame([RefusalCode::ChannelUnsupported, 'Slack refused the message (not_in_channel).'], [$notMember->code, $notMember->devMessage]);
        $this->assertNull($this->harness->store->get('sent:message-8'));
    }

    /**
     * A token Slack refuses is unavailable and the refusal names no token.
     */
    public function test_a_token_slack_refuses_is_unavailable_and_the_refusal_names_no_token(): void
    {
        $sent = $this->harness->transport(['botToken' => 'xoxb-0000000000-0000000000-RevokedRevokedRevoked'])->send(new OutgoingMessage('message-10', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame(RefusalCode::Unavailable, $sent->code);
        $this->assertStringContainsString('invalid_auth', $sent->message);
        $this->assertStringNotContainsString('Revoked', print_r($sent, true));
    }

    /**
     * Slack over its limit is unavailable so the message waits.
     */
    public function test_slack_over_its_limit_is_unavailable_so_the_message_waits(): void
    {
        $this->harness->slack->overLimit = true;

        $sent = $this->harness->transport()->send(new OutgoingMessage('message-11', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame(RefusalCode::Unavailable, $sent->code);
        $this->assertSame('Slack\'s chat.postMessage is over its rate limit for 30 seconds.', $sent->message, 'The wait is read from the Retry-After header.');
    }

    /**
     * Slack over its limit without saying how long is unavailable all the same.
     */
    public function test_slack_over_its_limit_without_saying_how_long_is_unavailable_all_the_same(): void
    {
        $this->harness->slack->overLimit = true;
        $this->harness->slack->retryAfter = null;

        $sent = $this->harness->transport()->send(new OutgoingMessage('message-11b', MessageChannel::Chat, MessageRecipient::destination(RecordedSlack::CHANNEL), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame([RefusalCode::Unavailable, 'Slack\'s chat.postMessage is over its rate limit.'], [$sent->code, $sent->message]);
    }

    /**
     * Slack out of reach is a time out whose message names no secret.
     */
    public function test_slack_out_of_reach_is_a_time_out_whose_message_names_no_secret(): void
    {
        $this->harness->slack->unreachable = true;

        try {
            $this->harness->transport()->send(new OutgoingMessage('message-12', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), null, 'Words.'));
            $this->fail('A time-out is thrown.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertSame('Slack\'s chat.postMessage could not be reached in time.', $timedOut->getMessage());
        }
    }

    /**
     * Without the token nothing is posted and nothing is called.
     */
    public function test_without_the_token_nothing_is_posted_and_nothing_is_called(): void
    {
        $sent = $this->harness->transport(['botToken' => null])->send(new OutgoingMessage('message-13', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame([RefusalCode::Unavailable, ['botToken']], [$sent->code, array_keys($sent->fields)]);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * A person's account is found by their email address.
     */
    public function test_a_person_s_account_is_found_by_their_email_address(): void
    {
        $transport = $this->harness->transport();

        $found = $transport->findAccountByEmail(RecordedSlack::ACCOUNT_EMAIL);
        $none = $transport->findAccountByEmail('stranger@example.org');
        $deactivated = $transport->findAccountByEmail(RecordedSlack::DEACTIVATED_EMAIL);

        $this->assertSame(RecordedSlack::ACCOUNT, $found);
        $this->assertNull($none);
        $this->assertNull($deactivated);
        $lookups = $this->harness->slack->requestsTo('users.lookupByEmail');
        $this->assertCount(3, $lookups);
        $this->assertTrue($lookups[0]->isForm());
        $this->assertSame(['email' => RecordedSlack::ACCOUNT_EMAIL], $lookups[0]->data());
    }

    /**
     * Finding an account with a token Slack refuses is unavailable.
     */
    public function test_finding_an_account_with_a_token_slack_refuses_is_unavailable(): void
    {
        $found = $this->harness->transport(['botToken' => 'xoxb-0000000000-0000000000-RevokedRevokedRevoked'])->findAccountByEmail(RecordedSlack::ACCOUNT_EMAIL);

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame(RefusalCode::Unavailable, $found->code);
    }

    /**
     * An address that is not one is never looked up.
     */
    public function test_an_address_that_is_not_one_is_never_looked_up(): void
    {
        $this->assertNull($this->harness->transport()->findAccountByEmail('not an address'));
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * Its own test reads whom the token belongs to and names the workspace.
     */
    public function test_its_own_test_reads_whom_the_token_belongs_to_and_names_the_workspace(): void
    {
        $outcome = $this->harness->transport()->selfTest();

        $this->assertTrue($outcome->passed);
        $this->assertSame('Slack took the token, for the workspace Example Workspace. 2 channel(s) are set for posts.', $outcome->detail);
        $this->assertCount(1, $this->harness->slack->requestsTo('auth.test'));
    }

    /**
     * Its own test says what is missing without calling.
     */
    public function test_its_own_test_says_what_is_missing_without_calling(): void
    {
        $outcome = $this->harness->transport(['botToken' => 'not-a-token'])->selfTest();

        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('bot token', $outcome->detail);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * Its own test says when events cannot be heard and a channel is not an id.
     */
    public function test_its_own_test_says_when_events_cannot_be_heard_and_a_channel_is_not_an_id(): void
    {
        $outcome = $this->harness->transport(['signingSecret' => null, 'channels' => RecordedSlack::CHANNEL.', #general'])->selfTest();

        $this->assertTrue($outcome->passed);
        $this->assertStringContainsString('1 channel(s) are set for posts. A channel set is not a channel\'s id', $outcome->detail);
        $this->assertStringContainsString('Events cannot be heard yet', $outcome->detail);
    }

    /**
     * Its own test with a token Slack refuses fails and says why.
     */
    public function test_its_own_test_with_a_token_slack_refuses_fails_and_says_why(): void
    {
        $outcome = $this->harness->transport(['botToken' => 'xoxb-0000000000-0000000000-RevokedRevokedRevoked'])->selfTest();

        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('invalid_auth', $outcome->detail);
    }

    /**
     * A dump of the settings shows no secret.
     */
    public function test_a_dump_of_the_settings_shows_no_secret(): void
    {
        $dump = print_r(SlackSettings::read(new PluginSettings(SlackHarness::settings())), true);

        $this->assertStringNotContainsString(RecordedSlack::TOKEN, $dump);
        $this->assertStringNotContainsString(SlackHarness::SIGNING_SECRET, $dump);
    }

    /**
     * Nothing of a message or a secret reaches the log.
     */
    public function test_nothing_of_a_message_or_a_secret_reaches_the_log(): void
    {
        $transport = $this->harness->transport();
        $transport->send(new OutgoingMessage('message-14', MessageChannel::Chat, MessageRecipient::person(RecordedSlack::ACCOUNT), 'Private subject', 'Private words.'));
        $transport->findAccountByEmail(RecordedSlack::ACCOUNT_EMAIL);

        $logged = (string) json_encode($this->harness->log->entries());
        foreach (['Private', RecordedSlack::TOKEN, RecordedSlack::ACCOUNT_EMAIL] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    /**
     * The blocks a message is shown with: one plain run of rich text.
     *
     * @param  string  $words  The words as written.
     * @return list<array<string, mixed>>
     */
    private static function shown(string $words): array
    {
        return [['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => [['type' => 'text', 'text' => $words]]]]]];
    }

    /**
     * The plugin's manifest, as the registry reads it.
     */
    private static function manifest(): PluginManifest
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Slack');
    }
}
