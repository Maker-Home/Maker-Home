<?php

declare(strict_types=1);

namespace Plugins\Twilio\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugins\Twilio\CallSignature;
use Plugins\Twilio\TwilioCall;
use Plugins\Twilio\TwilioPlugin;
use Tests\Support\Integrations\Conformance\TextReplyCases;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;
use Tests\Support\Integrations\RecordingTextReplies;

/**
 * The calls Twilio posts to the plugin (docs/design.md SEC-26, MSG-6, MSG-9) pass the `webhookReceiver`
 * conformance suite, as a receiver whose sender signs no time, and the cases a text transport's receiver
 * is held to for replies. A call is proven as Twilio's page on its security documents it, held to the
 * page's own worked example; a failed delivery state is reported as the plugin's table gives it; a reply
 * of stop or help reaches the core, and no reply's words are kept.
 */
final class TwilioReceiverTest extends WebhookReceiverConformance
{
    use TextReplyCases;

    /** The plugin's world, fresh for each test. */
    private TwilioHarness $harness;

    /** The plugin of the test, made once. */
    private ?TwilioPlugin $plugin = null;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new TwilioHarness;
        $this->plugin = null;
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->plugin ??= $this->harness->plugin();
    }

    /**
     * A failed delivery state of the record's message, its status told by the call's id, so two calls
     * about one message are two states of it.
     *
     * @param  string  $record  The message's id.
     * @param  string  $callId  Which call: the second is a state of its own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return TwilioHarness::call(TwilioHarness::state($record, $callId === 'call-2' ? 'failed' : 'undelivered', '30003'), $at);
    }

    /**
     * The same state signed with a secret that is not the account's.
     *
     * @param  string  $record  The message's id.
     * @param  string  $callId  Which call.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return TwilioHarness::call(TwilioHarness::state($record, 'undelivered', '30003'), $at, 'aSecretThatIsNotTheAccountsToken0');
    }

    /**
     * The same state, as it arrives a day after Twilio sent it: no time is signed, so nothing tells it.
     *
     * @param  string  $record  The message's id.
     * @param  string  $callId  Which call.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->genuineCall($record, $callId, $at->modify('+1 day'));
    }

    /**
     * The state with its number changed after it was signed.
     *
     * @param  string  $record  The message's id.
     * @param  string  $callId  Which call.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $call = $this->genuineCall($record, $callId, $at);

        return new IncomingWebhook(str_replace(urlencode(RecordedTwilio::MOBILE), urlencode('+15550109999'), $call->body), $call->contentType, $call->headers, $at);
    }

    /**
     * Twilio signs every call: none is asked back.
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
     * Twilio signs every call: none carries no proof.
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
     * No call is asked back.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * No call is asked back, so none names an address to ask.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * The host of each request made of Twilio, of which proving a call makes none.
     *
     * @param  WebhookReceiver  $receiver  The plugin.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return array_map(static fn (Request $request): string => (string) parse_url($request->url(), PHP_URL_HOST), $this->harness->twilio->requests());
    }

    /**
     * Twilio is never asked back.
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
     * It names every call by Twilio's id.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * Every call is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * Twilio signs no time into a call.
     */
    #[\Override]
    protected function signsNoTime(): bool
    {
        return true;
    }

    /**
     * What processing has done: the reports and the replies the core took.
     *
     * @param  WebhookReceiver  $receiver  The plugin.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return implode('|', array_keys($this->harness->reports->reports)).'|'.$this->harness->replies->effects();
    }

    /**
     * What a state carries and is never kept: the number it was sent from, the service and the fields of
     * Twilio's own.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return ['15017250604', RecordedTwilio::SERVICE, 'SmsStatus', 'ApiVersion', 'AccountSid'];
    }

    /**
     * Its manifest declares no asking back, as Twilio signs every call. A hook of the suite's, which the
     * suite declares.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Twilio');

        return in_array(WebhookReceiverAbility::VerifiesWithSender, $manifest->abilities, true);
    }

    /**
     * Never called, since it asks nobody back. A hook of the suite's, which the suite declares.
     *
     * @param  bool  $unreachable  Whether the sender cannot be reached, or answers 503.
     *
     * @throws \LogicException Always: Twilio is never asked back about a call.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        throw new \LogicException('Twilio signs every call, so its sender is never asked back.');
    }

    /**
     * It has no call to be asked back, signed badly or not, so none: a call whose signature does not
     * verify is refused at the door. A hook of the suite's, which the suite declares.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): null
    {
        return null;
    }

    /**
     * The plugin, the same for the whole of a case.
     */
    #[\Override]
    protected function textReceiver(): WebhookReceiver
    {
        return $this->receiver();
    }

    /**
     * The core's taker of replies.
     */
    #[\Override]
    protected function textReplies(): RecordingTextReplies
    {
        return $this->harness->replies;
    }

    /**
     * A reply, as Twilio posts an incoming message with Advanced Opt-Out off.
     *
     * @param  string  $from  The number.
     * @param  string  $words  The words.
     * @param  string  $callId  Made into the message's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function replyCall(string $from, string $words, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return TwilioHarness::call(TwilioHarness::message($from, $words, self::messageSid($callId)), $at);
    }

    /**
     * The worked example on Twilio's page gives the signature the page gives.
     */
    public function test_the_worked_example_on_twilio_s_page_gives_the_signature_the_page_gives(): void
    {
        $signature = CallSignature::of('https://example.com/myapp.php?foo=1&bar=2', [
            ['CallSid', 'CA1234567890ABCDE'],
            ['Caller', '+14158675310'],
            ['Digits', '1234'],
            ['From', '+14158675310'],
            ['To', '+18005551212'],
        ], '12345');

        $this->assertSame('L/OH5YylLD5NRKLltdqwSvS0BnU=', $signature);
    }

    /**
     * Fields are signed in byte order of their names whatever order they arrive in.
     */
    public function test_fields_are_signed_in_byte_order_of_their_names_whatever_order_they_arrive_in(): void
    {
        $sorted = CallSignature::of('https://example.org/calls', [['Body', 'x'], ['body', 'y'], ['_a', 'z']], 'secret');

        $this->assertSame($sorted, CallSignature::of('https://example.org/calls', [['_a', 'z'], ['body', 'y'], ['Body', 'x']], 'secret'));
        $this->assertSame(base64_encode(hash_hmac('sha1', 'https://example.org/callsBodyx_azbodyy', 'secret', true)), $sorted, 'Capitals sort before an underscore, which sorts before small letters.');
    }

    /**
     * A field Twilio adds without notice still verifies.
     */
    public function test_a_field_twilio_adds_without_notice_still_verifies(): void
    {
        $proof = $this->receiver()->verify(TwilioHarness::call([...TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), 'ChannelPrefix' => 'sms', 'ANewField' => 'its value'], new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
    }

    /**
     * A value with a space at either end verifies as it arrived.
     */
    public function test_a_value_with_a_space_at_either_end_verifies_as_it_arrived(): void
    {
        $call = TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, '  Stop ', self::messageSid('spaced')), new \DateTimeImmutable('@1800000000'));

        $proof = $this->receiver()->verify($call);
        $processed = $this->receiver()->handle(TwilioHarness::stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'Nothing is trimmed before the signature is checked.');
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([TwilioHarness::PHONE], $this->harness->replies->stopped, 'The words are trimmed only to read them.');
    }

    /**
     * A call signed over another address or with another secret or none is refused.
     */
    public function test_a_call_signed_over_another_address_or_with_another_secret_or_none_is_refused(): void
    {
        $call = TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000'));
        $unsigned = new IncomingWebhook($call->body, $call->contentType, [], $call->receivedAt);

        foreach ([
            $this->harness->plugin(['callAddress' => 'https://server.example.org/api/v1/incomingWebhooks/twilioPluginId'])->verify($call),
            $this->harness->plugin(['signingSecret' => 'anotherSecretOfTheAccount'])->verify($call),
            $this->receiver()->verify($unsigned),
        ] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        }
    }

    /**
     * The fragment of the address is not signed.
     */
    public function test_the_fragment_of_the_address_is_not_signed(): void
    {
        $proof = $this->harness->plugin(['callAddress' => 'https://server.example.org:8443/api/v1/incomingWebhooks/twilioPluginId#rc=2'])->verify(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
    }

    /**
     * A call for another account is refused.
     */
    public function test_a_call_for_another_account_is_refused(): void
    {
        $proof = $this->receiver()->verify(TwilioHarness::call([...TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), 'AccountSid' => 'AC'.str_repeat('9', 32)], new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * A call signed with the account's own signing key is proven with either algorithm.
     */
    public function test_a_call_signed_with_the_account_s_own_signing_key_is_proven_with_either_algorithm(): void
    {
        $plugin = $this->harness->plugin(['signingKeyId' => 'SharedKey01', 'signingSecret' => 'theSigningKeysSecret']);

        foreach (['HMAC_SHA256' => 'sha256', 'HMAC_SHA1' => 'sha1'] as $named => $algorithm) {
            $call = TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000'), 'theSigningKeysSecret', ['x-twilio-webhooks-signature-settings' => "key=SharedKey01,algorithm={$named}"], $algorithm);
            $proof = $plugin->verify($call);

            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, $named);
        }
    }

    /**
     * A call naming another signing key cannot be proven now and an admin hears of it once an hour.
     */
    public function test_a_call_naming_another_signing_key_cannot_be_proven_now_and_an_admin_hears_of_it_once_an_hour(): void
    {
        $plugin = $this->harness->plugin(['signingKeyId' => 'SharedKey01', 'signingSecret' => 'theSigningKeysSecret']);
        $call = TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000'), 'theNewKeysSecret', ['x-twilio-webhooks-signature-settings' => 'key=SharedKey02,algorithm=HMAC_SHA256'], 'sha256');

        $first = $plugin->verify($call);
        $second = $plugin->verify($call);

        foreach ([$first, $second] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, 'The setting may be out of date, so the call is not taken as a forgery.');
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertCount(1, $this->harness->log->messages('error'));
    }

    /**
     * A call with no key named while a signing key is set is refused.
     */
    public function test_a_call_with_no_key_named_while_a_signing_key_is_set_is_refused(): void
    {
        $proof = $this->harness->plugin(['signingKeyId' => 'SharedKey01'])->verify(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * Without the settings for calls nothing can be told.
     */
    public function test_without_the_settings_for_calls_nothing_can_be_told(): void
    {
        foreach (['signingSecret' => null, 'callAddress' => 'https://server.example.org/calls?plugin=twilio', 'accountSid' => null] as $key => $value) {
            $proof = $this->harness->plugin([$key => $value])->verify(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('a', 32), 'delivered'), new \DateTimeImmutable('@1800000000')));

            $this->assertInstanceOf(Refusal::class, $proof, $key);
            $this->assertSame(RefusalCode::Unavailable, $proof->code);
        }
    }

    /**
     * A state is named by its message and status and a message by its message.
     */
    public function test_a_state_is_named_by_its_message_and_status_and_a_message_by_its_message(): void
    {
        $sid = 'SM'.str_repeat('b', 32);
        $state = $this->receiver()->verify(TwilioHarness::call(TwilioHarness::state($sid, 'sent'), new \DateTimeImmutable('@1800000000')));
        $message = $this->receiver()->verify(TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, 'Hello', $sid), new \DateTimeImmutable('@1800000000')));
        $neither = $this->receiver()->verify(TwilioHarness::call(['AccountSid' => RecordedTwilio::ACCOUNT, 'Something' => 'else'], new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $state);
        $this->assertSame([$sid, $sid.':sent'], [$state->recordKey, $state->eventId]);
        $this->assertNull($state->response, 'A state is answered with no body.');
        $this->assertInstanceOf(WebhookVerification::class, $message);
        $this->assertSame([TwilioHarness::PHONE, $sid], [$message->recordKey, $message->eventId], 'A message is about the number it came from.');
        $this->assertSame([TwilioPlugin::NO_REPLY, WebhookResponse::XML_TYPE], [$message->response?->body, $message->response?->contentType], 'A message is answered with an empty document, never with plain text, which Twilio would text back.');
        $this->assertInstanceOf(WebhookVerification::class, $neither);
        $this->assertSame([WebhookVerificationStatus::Verified, null], [$neither->status, $neither->eventId], 'A signed call of neither type is proven, and needs nothing done.');
        $this->assertInstanceOf(WebhookResult::class, $this->receiver()->handle(TwilioHarness::stored(TwilioHarness::call(['AccountSid' => RecordedTwilio::ACCOUNT, 'Something' => 'else'], new \DateTimeImmutable('@1800000000')))));
    }

    /**
     * Each row of the plugin's table of delivery states.
     *
     * @return array<string, array{string, ?string, ?bool, bool, bool}>
     */
    public static function states(): array
    {
        return [
            'delivered' => ['delivered', null, null, false, false],
            'sent' => ['sent', null, null, false, false],
            'queued' => ['queued', null, null, false, false],
            'an unknown number' => ['undelivered', '30005', true, false, false],
            'a landline' => ['failed', '30006', true, false, false],
            'opted out at Twilio' => ['undelivered', '21610', false, true, false],
            'unreachable' => ['undelivered', '30003', false, false, false],
            'blocked' => ['undelivered', '30004', false, false, false],
            'unknown error' => ['failed', '30008', false, false, false],
            'no code' => ['failed', null, false, false, false],
            'a queue overflow' => ['failed', '30001', false, false, true],
            'filtered' => ['undelivered', '30007', false, false, true],
            'a sender not registered' => ['failed', '30034', false, false, true],
            'a validity run out' => ['failed', '30036', false, false, true],
        ];
    }

    /**
     * @param  string  $status  The state.
     * @param  ?string  $code  Its error code.
     * @param  ?bool  $permanent  Whether a bounce reported is for good; null for no report.
     * @param  bool  $stops  Whether it is a stop as well.
     * @param  bool  $alerts  Whether an admin hears of it.
     */
    #[DataProvider('states')]
    public function test_each_delivery_state_is_reported_as_the_table_gives_it(string $status, ?string $code, ?bool $permanent, bool $stops, bool $alerts): void
    {
        $sid = 'SM'.str_repeat('c', 32);
        $call = TwilioHarness::call(TwilioHarness::state($sid, $status, $code), new \DateTimeImmutable('@1800000000'));

        $processed = $this->receiver()->handle(TwilioHarness::stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $reports = array_values($this->harness->reports->reports);
        if ($permanent === null) {
            $this->assertSame([], $reports);
        } else {
            $this->assertCount(1, $reports);
            $this->assertSame([$sid, DeliveryReportType::Bounced, RecordedTwilio::MOBILE, $permanent, 1800000000], [$reports[0]->externalMessageId, $reports[0]->type, $reports[0]->address, $reports[0]->permanent, $reports[0]->at->getTimestamp()]);
        }
        $this->assertSame($stops ? [RecordedTwilio::MOBILE] : [], $this->harness->replies->stopped);
        $this->assertCount($alerts ? 1 : 0, $this->harness->log->messages('error'));
    }

    /**
     * An admin hears of a fault of the sender's at most once an hour.
     */
    public function test_an_admin_hears_of_a_fault_of_the_sender_s_at_most_once_an_hour(): void
    {
        foreach (['c', 'd', 'e'] as $letter) {
            $this->receiver()->handle(TwilioHarness::stored(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat($letter, 32), 'failed', '30034'), new \DateTimeImmutable('@1800000000'))));
        }

        $this->assertCount(3, $this->harness->reports->reports);
        $this->assertCount(1, $this->harness->log->messages('error'));
    }

    /**
     * A failed state that names no number reports nothing and says so.
     */
    public function test_a_failed_state_that_names_no_number_reports_nothing_and_says_so(): void
    {
        $processed = $this->receiver()->handle(TwilioHarness::stored(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('c', 32), 'undelivered', '30005', null), new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertStringContainsString('no report could be made', $processed->summary);
        $this->assertSame([], $this->harness->reports->reports);
    }

    /**
     * A stop, a request for help and a start in each form Twilio may send them.
     *
     * @return array<string, array{string, ?string, ?string}>
     */
    public static function replies(): array
    {
        $cases = [];
        foreach (TwilioCall::STOP_WORDS as $word) {
            $cases["{$word} in capitals"] = [$word, null, 'stop'];
            $cases["{$word} in small letters"] = [strtolower($word), null, 'stop'];
        }

        return [
            ...$cases,
            'Stop in mixed case' => ['sToP', null, 'stop'],
            'a stop by Advanced Opt-Out' => ['Please end these', 'STOP', 'stop'],
            'help' => ['help', null, 'help'],
            'help by Advanced Opt-Out' => ['INFO', 'HELP', 'help'],
            'start' => ['START', null, null],
            'unstop' => ['unstop', null, null],
            'a start by Advanced Opt-Out' => ['YES', 'START', null],
            'stop please' => ['stop please', null, null],
            'anything else' => ['See you Tuesday', null, null],
        ];
    }

    /**
     * @param  string  $words  What the person wrote.
     * @param  ?string  $optOutType  What Advanced Opt-Out says it is.
     * @param  ?string  $taken  What the core is handed: stop, help, or nothing.
     */
    #[DataProvider('replies')]
    public function test_a_reply_is_handed_to_the_core_as_what_it_says(string $words, ?string $optOutType, ?string $taken): void
    {
        $call = TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, $words, self::messageSid($words), $optOutType), new \DateTimeImmutable('@1800000000'));

        $proof = $this->receiver()->verify($call);
        $processed = $this->receiver()->handle(TwilioHarness::stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([$taken === 'stop' ? [TwilioHarness::PHONE] : [], $taken === 'help' ? [TwilioHarness::PHONE] : []], [$this->harness->replies->stopped, $this->harness->replies->helped]);
        $this->assertStringNotContainsString(RecordingTextReplies::STOP_WORDS, $processed->summary, 'The core\'s words are not sent back: Twilio has replied already.');
    }

    /**
     * What is kept of a message holds no body no place and for any other message no number.
     */
    public function test_what_is_kept_of_a_message_holds_no_body_no_place_and_for_any_other_message_no_number(): void
    {
        $sid = self::messageSid('kept');
        $stop = TwilioHarness::stored(TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, 'STOP', $sid), new \DateTimeImmutable('@1800000000')));
        $other = TwilioHarness::stored(TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, 'START', $sid), new \DateTimeImmutable('@1800000000')));
        $media = TwilioHarness::stored(TwilioHarness::call([...TwilioHarness::message(TwilioHarness::PHONE, 'help', $sid), 'NumMedia' => '1', 'MediaUrl0' => 'https://api.twilio.com/media/ME0'], new \DateTimeImmutable('@1800000000')));

        $this->assertSame('MessageSid='.$sid.'&OptOutType=STOP&From=%2B15550104478', $stop->body);
        $this->assertSame('MessageSid='.$sid, $other->body, 'A start is kept as its message alone.');
        $this->assertSame('MessageSid='.$sid.'&OptOutType=HELP&From=%2B15550104478', $media->body);
        foreach ([$stop->body, $other->body, $media->body] as $kept) {
            foreach (['Body', 'SPRINGFIELD', 'IL', '62701', 'FromCountry', 'MediaUrl', 'START'] as $never) {
                $this->assertStringNotContainsString($never, $kept);
            }
        }
    }

    /**
     * A report the core cannot take holds the call.
     */
    public function test_a_report_the_core_cannot_take_holds_the_call(): void
    {
        $this->harness->reports->refusing = true;

        $processed = $this->receiver()->handle(TwilioHarness::stored(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('c', 32), 'undelivered', '30005'), new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(Refusal::class, $processed);
        $this->assertSame(RefusalCode::Unavailable, $processed->code);
    }

    /**
     * A stop from a failed state the core cannot take holds the call.
     */
    public function test_a_stop_from_a_failed_state_the_core_cannot_take_holds_the_call(): void
    {
        $this->harness->replies->refusing = true;

        $processed = $this->receiver()->handle(TwilioHarness::stored(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('c', 32), 'undelivered', '21610'), new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(Refusal::class, $processed);
        $this->assertSame([], $this->harness->reports->reports, 'Nothing is reported until the stop is taken.');
    }

    /**
     * A state and a stop processed twice tell the core once.
     */
    public function test_a_state_and_a_stop_processed_twice_tell_the_core_once(): void
    {
        $state = TwilioHarness::stored(TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('c', 32), 'undelivered', '21610'), new \DateTimeImmutable('@1800000000')));
        $stop = TwilioHarness::stored(TwilioHarness::call(TwilioHarness::message(RecordedTwilio::MOBILE, 'STOP', self::messageSid('twice')), new \DateTimeImmutable('@1800000000')));

        foreach ([$state, $stop, $state, $stop] as $call) {
            $this->receiver()->handle($call);
        }

        $this->assertCount(1, $this->harness->reports->reports);
        $this->assertSame([RecordedTwilio::MOBILE], $this->harness->replies->stopped, 'The core takes a stop twice with no further effect.');
    }

    /**
     * No call is asked back.
     */
    public function test_no_call_is_asked_back(): void
    {
        $proof = $this->receiver()->verifyWithSender(TwilioHarness::stored($this->genuineCall('record-1', 'call-1', new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->twilio->requests());
    }

    /**
     * Nothing of a call a number or a secret reaches the log a refusal or a summary.
     */
    public function test_nothing_of_a_call_a_number_or_a_secret_reaches_the_log_a_refusal_or_a_summary(): void
    {
        $plugin = $this->harness->plugin(['signingKeyId' => 'SharedKey01']);
        $said = [];
        foreach ([
            TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, 'STOP', self::messageSid('log-1')), new \DateTimeImmutable('@1800000000')),
            TwilioHarness::call(TwilioHarness::message(TwilioHarness::PHONE, 'Private words', self::messageSid('log-2')), new \DateTimeImmutable('@1800000000'), null, ['x-twilio-webhooks-signature-settings' => 'key=SharedKey02,algorithm=HMAC_SHA1']),
            TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('c', 32), 'failed', '30034'), new \DateTimeImmutable('@1800000000')),
            TwilioHarness::call(TwilioHarness::state('SM'.str_repeat('d', 32), 'failed', '21610'), new \DateTimeImmutable('@1800000000')),
        ] as $call) {
            foreach ([$plugin->verify($call), $this->receiver()->verify($call)] as $proof) {
                $said[] = $proof instanceof Refusal ? print_r($proof, true) : (string) $proof->reason;
            }
            $said[] = print_r($this->receiver()->handle(TwilioHarness::stored($call)), true);
            $said[] = print_r($this->receiver()->handle(new IncomingWebhook($call->body, $call->contentType, [], $call->receivedAt)), true);
        }

        $written = json_encode($this->harness->log->entries()).implode("\n", $said);
        foreach (['Private', '5550104478', '5550100001', TwilioHarness::AUTH_TOKEN, 'SPRINGFIELD', '62701'] as $never) {
            $this->assertStringNotContainsString($never, $written);
        }
    }

    /**
     * A message's id of Twilio's form, made from a name.
     *
     * @param  string  $name  The name.
     */
    private static function messageSid(string $name): string
    {
        return 'SM'.substr(hash('sha256', $name), 0, 32);
    }
}
