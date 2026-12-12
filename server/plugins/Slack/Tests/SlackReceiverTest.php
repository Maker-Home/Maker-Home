<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\ReplyReceived;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\MessageReplyCases;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;
use Tests\Support\Integrations\RecordingMessageReplies;

/**
 * The events Slack posts to the app (docs/design.md SEC-26, SLK-11) pass the `webhookReceiver`
 * conformance suite, and are proven as Slack documents: the HMAC-SHA256 under the signing secret of
 * `v0:<timestamp>:<body>`, a timestamp within five minutes of arrival, and nothing fetched. The address
 * check is answered with its challenge once it is proven. It receives replies (EVT-46): a person's message
 * in the thread under one of the app's direct messages is handed to the core as a reply to it, one outside a
 * thread is answered with the core's words where it was typed, and a bot's message, the app's own among them,
 * is handed nothing.
 */
final class SlackReceiverTest extends WebhookReceiverConformance
{
    use MessageReplyCases;

    /** The `ts` of a direct message the app posted, which a reply in its thread carries. */
    private const string POSTED_TS = '1799999000.000100';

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
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->transport();
    }

    /**
     * A change to the record's account, signed with the app's secret.
     *
     * @param  string  $record  The account's id.
     * @param  string  $callId  Made into the call's event id.
     * @param  \DateTimeImmutable  $at  When it arrives, a moment after Slack sent it.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return SlackHarness::call(SlackHarness::event('user_change', ['id' => $record, 'deleted' => false], self::eventId($callId), $at), $at->modify('-2 seconds'), $at);
    }

    /**
     * The same call signed with a secret that is not the app's.
     *
     * @param  string  $record  The account's id.
     * @param  string  $callId  Made into the call's event id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return SlackHarness::call(SlackHarness::event('user_change', ['id' => $record, 'deleted' => false], self::eventId($callId), $at), $at->modify('-2 seconds'), $at, str_repeat('0', 32));
    }

    /**
     * A genuine call signed an hour before it arrives.
     *
     * @param  string  $record  The account's id.
     * @param  string  $callId  Made into the call's event id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return SlackHarness::call(SlackHarness::event('user_change', ['id' => $record, 'deleted' => false], self::eventId($callId), $at), $at->modify('-1 hour'), $at);
    }

    /**
     * A genuine call with another account put in its body after it was signed.
     *
     * @param  string  $record  The account's id.
     * @param  string  $callId  Made into the call's event id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->genuineCall($record, $callId, $at);
        $changed = SlackHarness::event('user_change', ['id' => $record.'-other', 'deleted' => false], self::eventId($callId), $at);

        return new IncomingWebhook($changed, $signed->contentType, $signed->headers, $at);
    }

    /**
     * Slack does not ask back, so no call goes unconfirmed.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * Slack signs every call, so none is unsigned.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * Slack names each event by its own id, under the signature.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * What processing has done: the warnings it logged, since nothing else is acted on.
     *
     * @param  WebhookReceiver  $receiver  The plugin.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return implode(',', $this->harness->log->messages('warning'));
    }

    /**
     * An event with the account's id is about the account and one without is about itself.
     */
    public function test_an_event_with_the_account_s_id_is_about_the_account_and_one_without_is_about_itself(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();

        $byId = $transport->verify(SlackHarness::call(SlackHarness::event('app_home_opened', 'U0123ABCDE', 'Ev0123ABCDE', $at), $at, $at));
        $byNone = $transport->verify(SlackHarness::call(SlackHarness::event('tokens_revoked', '', 'Ev0456ABCDE', $at), $at, $at));

        $this->assertInstanceOf(WebhookVerification::class, $byId);
        $this->assertSame([WebhookVerificationStatus::Verified, 'U0123ABCDE'], [$byId->status, $byId->recordKey]);
        $this->assertInstanceOf(WebhookVerification::class, $byNone);
        $this->assertSame([WebhookVerificationStatus::Verified, 'Ev0456ABCDE'], [$byNone->status, $byNone->recordKey]);
    }

    /**
     * A call sent more than five minutes before it arrives is refused.
     */
    public function test_a_call_sent_more_than_five_minutes_before_it_arrives_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verify(SlackHarness::call(SlackHarness::event('user_change', 'U0123ABCDE', 'Ev0123ABCDE', $at), $at->modify('-301 seconds'), $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Refused, 'The call was not sent recently.'], [$proof->status, $proof->reason]);
    }

    /**
     * A call that says it was sent more than five minutes ahead is refused.
     */
    public function test_a_call_that_says_it_was_sent_more_than_five_minutes_ahead_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verify(SlackHarness::call(SlackHarness::event('user_change', 'U0123ABCDE', 'Ev0123ABCDE', $at), $at->modify('+301 seconds'), $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * A body changed after it was signed is refused.
     */
    public function test_a_body_changed_after_it_was_signed_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $signed = SlackHarness::call(SlackHarness::event('user_change', 'U0123ABCDE', 'Ev0123ABCDE', $at), $at, $at);
        $changed = new IncomingWebhook(str_replace('U0123ABCDE', 'U0999OTHERX', $signed->body), $signed->contentType, $signed->headers, $at);

        $proof = $this->harness->transport()->verify($changed);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Refused, 'The call\'s signature does not verify under the signing secret in the settings.'], [$proof->status, $proof->reason]);
    }

    /**
     * A call with no signature is refused.
     */
    public function test_a_call_with_no_signature_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verify(new IncomingWebhook(SlackHarness::event('user_change', 'U0123ABCDE', 'Ev0123ABCDE', $at), 'application/json', [], $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Refused, 'The call carries no signature of Slack\'s.'], [$proof->status, $proof->reason]);
    }

    /**
     * Without the signing secret nothing can be told.
     */
    public function test_without_the_signing_secret_nothing_can_be_told(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport(['signingSecret' => null])->verify(SlackHarness::call(SlackHarness::event('user_change', 'U0123ABCDE', 'Ev0123ABCDE', $at), $at, $at));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A signed body that is no call of Slack's is refused.
     */
    public function test_a_signed_body_that_is_no_call_of_slack_s_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verify(SlackHarness::call('{"type":"something_else"}', $at, $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * An event is named by Slack's own id for it, which a retry carries unchanged, and the address check,
     * which carries none, by nothing.
     */
    public function test_an_event_is_named_by_slack_s_event_id_and_the_address_check_by_none(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();

        $event = $transport->verify($this->genuineCall('U0123ABCDE', 'named', $at));
        $check = $transport->verify(SlackHarness::call(SlackHarness::urlVerification('3eZbrw1aBm2rZgRNFdxV2595E9CY3gmdALWMmHkvFXO7tYXAYM8P'), $at, $at));

        $this->assertInstanceOf(WebhookVerification::class, $event);
        $this->assertSame(self::eventId('named'), $event->eventId, 'Slack sends a retry with the same event id.');
        $this->assertInstanceOf(WebhookVerification::class, $check);
        $this->assertNull($check->eventId);
    }

    /**
     * The address check is answered with its challenge once it is proven.
     */
    public function test_the_address_check_is_answered_with_its_challenge_once_it_is_proven(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $challenge = '3eZbrw1aBm2rZgRNFdxV2595E9CY3gmdALWMmHkvFXO7tYXAYM8P';
        $transport = $this->harness->transport();

        $proof = $transport->verify(SlackHarness::call(SlackHarness::urlVerification($challenge), $at, $at));
        $forged = $transport->verify(SlackHarness::call(SlackHarness::urlVerification($challenge), $at, $at, str_repeat('0', 32)));
        $notTheCheck = $transport->verify($this->genuineCall('U0123ABCDE', 'check', $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, 'urlVerification'], [$proof->status, $proof->recordKey]);
        $this->assertSame([$challenge, 'text/plain; charset=utf-8'], [$proof->response?->body, $proof->response?->contentType]);
        $this->assertInstanceOf(WebhookVerification::class, $forged);
        $this->assertSame(WebhookVerificationStatus::Refused, $forged->status);
        $this->assertNull($forged->response, 'A call not proven is given no answer.');
        $this->assertInstanceOf(WebhookVerification::class, $notTheCheck);
        $this->assertNull($notTheCheck->response, 'Any other call is answered with no body.');
    }

    /**
     * No call is asked back.
     */
    public function test_no_call_is_asked_back(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verifyWithSender(SlackHarness::stored($this->genuineCall('U0123ABCDE', 'asked', $at)));

        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * Word that the app was removed or its token revoked is warned of.
     */
    public function test_word_that_the_app_was_removed_or_its_token_revoked_is_warned_of(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();

        $uninstalled = $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::event('app_uninstalled', '', 'Ev0789ABCDE', $at), $at, $at)));
        $limited = $transport->handle(SlackHarness::stored(SlackHarness::call('{"token":"Jhj5dZrVaK7ZwHHjRyZWjbDl","type":"app_rate_limited","team_id":"T0123ABCDE","minute_rate_limited":1800000000,"api_app_id":"A0123ABCDE"}', $at, $at)));

        $this->assertInstanceOf(WebhookResult::class, $uninstalled);
        $this->assertStringContainsString('removed from the workspace', $uninstalled->summary);
        $this->assertInstanceOf(WebhookResult::class, $limited);
        $this->assertTrue($this->harness->log->has('warning', 'The Slack app was removed or its token revoked'));
        $this->assertTrue($this->harness->log->has('warning', 'Slack held back events to the app, which was over its limit'));
    }

    /**
     * Nothing of a call or a secret reaches the log.
     */
    public function test_nothing_of_a_call_or_a_secret_reaches_the_log(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();
        $call = $this->genuineCall('U0123ABCDE', 'logged', $at);
        $transport->verify($call);
        $transport->handle(SlackHarness::stored($call));
        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::event('tokens_revoked', '', 'Ev0999ABCDE', $at), $at, $at)));

        $logged = (string) json_encode($this->harness->log->entries());
        foreach (['U0123ABCDE', 'Jhj5dZrVaK7ZwHHjRyZWjbDl', SlackHarness::SIGNING_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    /**
     * An event id of Slack's form, made from an id of the call's own.
     *
     * @param  string  $callId  The id.
     */
    private static function eventId(string $callId): string
    {
        return 'Ev'.strtoupper(substr(hash('sha256', $callId), 0, 10));
    }

    /**
     * Slack signs every event, so each is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * Its calls carry nothing of a card, and it keeps them whole.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return [];
    }

    /**
     * Slack signs every call, and one whose signature does not verify is refused at the door.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * Whether its manifest declares that it asks back, as the manifest says: it does not.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Slack')->declares(WebhookReceiverAbility::VerifiesWithSender);
    }

    /**
     * Slack is never asked back, so it is never made to fail when asked.
     *
     * @param  bool  $unreachable  Unused.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->fail('Slack is never asked back, so it is never made to fail when asked.');
    }

    /**
     * It has no call that is signed and still to be asked back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * It asks nobody back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * It asks its sender nothing about a call.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return [];
    }

    /**
     * It asks nobody back.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [];
    }

    /**
     * Its manifest keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * A message outside a thread is answered with the core's words where it was typed.
     */
    public function test_a_message_outside_a_thread_is_answered_with_the_core_s_words_where_it_was_typed(): void
    {
        $this->harness->replies->result = new ReplyReceived(false, 'To answer a message, reply in its thread.');
        $at = new \DateTimeImmutable('@1800000000');

        $processed = $this->harness->transport()->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'Hello?', null, 'Ev0REPLY0005', $at), $at, $at)));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $posts = $this->harness->slack->requestsTo('chat.postMessage');
        $this->assertCount(1, $posts);
        $this->assertSame([RecordedSlack::DIRECT, 'To answer a message, reply in its thread.'], [$posts[0]->data()['channel'], $posts[0]->data()['text']]);
        $this->assertArrayNotHasKey('thread_ts', $posts[0]->data());
    }

    /**
     * A reply placed, and one the core says nothing of, post nothing back.
     */
    public function test_a_reply_placed_and_one_the_core_says_nothing_of_post_nothing_back(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();

        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'Thanks', self::POSTED_TS, 'Ev0REPLY0006', $at), $at, $at)));
        $this->harness->replies->result = new ReplyReceived(false);
        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'Thanks again', self::POSTED_TS, 'Ev0REPLY0007', $at), $at, $at)));

        $this->assertSame([], $this->harness->slack->requestsTo('chat.postMessage'));
    }

    /**
     * An edit and another channel's message are not replies, and a reply's files are counted.
     */
    public function test_an_edit_a_file_and_another_channel_s_message_are_not_replies_and_files_are_counted(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();

        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'Changed', self::POSTED_TS, 'Ev0REPLY0008', $at, ['subtype' => 'message_changed']), $at, $at)));
        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'In a channel', self::POSTED_TS, 'Ev0REPLY0009', $at, ['channel_type' => 'channel']), $at, $at)));
        $transport->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, 'Here is a photo', self::POSTED_TS, 'Ev0REPLY0010', $at, ['files' => [['id' => 'F1'], ['id' => 'F2']]]), $at, $at)));

        $this->assertCount(1, $this->harness->replies->received, 'Only the person\'s own new message is a reply.');
        $this->assertSame(['Here is a photo', 2], [$this->harness->replies->received[0]->text, $this->harness->replies->received[0]->attachmentsDropped]);
    }

    /**
     * A reply Slack sent with its formatting is handed in as plain text.
     */
    public function test_a_reply_s_slack_formatting_is_handed_in_as_plain_text(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $typed = 'Ask <@U0456OTHERX|sam> &amp; see <https://example.org/kit|the kit list> or <https://example.org> &lt;3';

        $this->harness->transport()->handle(SlackHarness::stored(SlackHarness::call(SlackHarness::directMessage(RecordedSlack::ACCOUNT, $typed, self::POSTED_TS, 'Ev0REPLY0011', $at), $at, $at)));

        $this->assertSame('Ask @sam & see the kit list (https://example.org/kit) or https://example.org <3', $this->harness->replies->received[0]->text);
    }

    /**
     * The plugin, which receives replies.
     */
    #[\Override]
    protected function messageReceiver(): WebhookReceiver
    {
        return $this->harness->transport();
    }

    /**
     * The core's handler of replies the plugin was given.
     */
    #[\Override]
    protected function messageReplies(): RecordingMessageReplies
    {
        return $this->harness->replies;
    }

    /**
     * A message typed in the app's direct messages, in the thread under the app's message where one is named.
     *
     * @param  ?string  $answers  The outside id of the app's message, `{channel}:{ts}`; null for none.
     * @param  string  $from  The account that typed it.
     * @param  string  $words  What they typed.
     * @param  string  $callId  Made into the call's event id.
     */
    #[\Override]
    protected function messageReplyCall(?string $answers, string $from, string $words, string $callId): IncomingWebhook
    {
        $at = new \DateTimeImmutable('@1800000000');

        return SlackHarness::call(SlackHarness::directMessage($from, $words, $answers === null ? null : explode(':', $answers)[1], self::eventId($callId), $at), $at, $at);
    }

    /**
     * The same message as a bot posts it, the app's own among them: it carries `bot_id`.
     *
     * @param  string  $answers  The outside id of the app's message.
     * @param  string  $callId  Made into the call's event id.
     */
    #[\Override]
    protected function automaticReplyCall(string $answers, string $callId): IncomingWebhook
    {
        $at = new \DateTimeImmutable('@1800000000');

        return SlackHarness::call(SlackHarness::directMessage(RecordedSlack::APP_ACCOUNT, 'A message the app posted.', explode(':', $answers)[1], self::eventId($callId), $at, ['bot_id' => 'B0123ABCDE']), $at, $at);
    }

    /**
     * The outside id of a direct message the app posted, as the plugin answers it.
     */
    #[\Override]
    protected function answeredMessage(): string
    {
        return RecordedSlack::DIRECT.':'.self::POSTED_TS;
    }

    /**
     * The account a reply comes from.
     */
    #[\Override]
    protected function replySender(): string
    {
        return RecordedSlack::ACCOUNT;
    }
}
