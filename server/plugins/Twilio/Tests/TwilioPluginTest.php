<?php

declare(strict_types=1);

namespace Plugins\Twilio\Tests;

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
use Plugins\Twilio\TwilioApi;
use Plugins\Twilio\TwilioSettings;
use Tests\Support\Integrations\Conformance\MessageTransportInterfaceConformance;

/**
 * Texts through Twilio (docs/design.md MSG-1, MSG-9, D206) pass the `messageTransportInterface`
 * conformance suite with the abilities its manifest declares, and are sent as Twilio's reference documents
 * creating a message: one call, a form, through the Messaging Service, with the API key as basic
 * authentication; each of Twilio's refusals is answered as the plugin's table gives it, and nothing of a
 * text, a number, Twilio's own words or a secret reaches a refusal or the log.
 */
final class TwilioPluginTest extends MessageTransportInterfaceConformance
{
    /** The plugin's world, fresh for each test. */
    private TwilioHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new TwilioHarness;
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function transport(): MessageTransportInterface
    {
        return $this->harness->plugin();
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
     * A mobile number Twilio sends to.
     *
     * @param  MessageChannel  $channel  The channel, which is text.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return RecordedTwilio::MOBILE;
    }

    /**
     * It carries to no destination.
     */
    #[\Override]
    protected function destination(): string
    {
        return 'none';
    }

    /**
     * Its manifest fits the contracts and says it carries texts and reports deliveries.
     */
    public function test_its_manifest_fits_the_contracts_and_says_it_carries_texts_and_reports_deliveries(): void
    {
        $manifest = self::manifest();

        $this->assertNull(PluginFolders::unfit($manifest));
        $this->assertSame(Capability::MessageTransportInterface, $manifest->capability);
        $this->assertSame([MessageTransportAbility::CarriesText, MessageTransportAbility::ReportsDeliveries], $this->abilities());
        $this->assertTrue($manifest->declares(WebhookReceiverAbility::RespondsWithBody), 'An incoming message is answered with an empty document.');
        $this->assertNotNull($manifest->webhookContractVersion);
        $this->assertSame([], $manifest->webhookHeaders, 'No header is needed after the door.');
        $this->assertTrue(PluginFolders::reachesOutside($manifest), 'It reaches an outside system, so a developer\'s machine holds it back.');
        foreach (['apiKeySecret' => true, 'signingSecret' => true, 'accountSid' => false, 'apiKeySid' => false, 'messagingServiceSid' => false, 'callAddress' => false, 'signingKeyId' => false, 'validitySeconds' => false] as $key => $secret) {
            $this->assertSame($secret, $manifest->setting($key)?->secret, $key);
            $this->assertNotSame('', $manifest->setting($key)->description, $key);
        }
        $this->assertStringContainsString('full authority', (string) $manifest->leastAuthority, 'Without a signing key it holds the account\'s token, and says so.');
    }

    /**
     * A text is sent as one call with exactly its fields and the key as basic authentication.
     */
    public function test_a_text_is_sent_as_one_call_with_exactly_its_fields_and_the_key_as_basic_authentication(): void
    {
        $sent = $this->harness->plugin()->send(new OutgoingMessage('message-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), 'Your card was declined', 'Update it in the portal & try again <today>.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertSame('SM'.str_repeat('0', 31).'1', $sent->externalId);
        $this->assertSame(1800000000, $sent->sentAt->getTimestamp());
        $requests = $this->harness->twilio->requests();
        $this->assertCount(1, $requests);
        $this->assertSame(['POST', TwilioApi::API_ADDRESS.RecordedTwilio::ACCOUNT.'/Messages.json'], [$requests[0]->method(), $requests[0]->url()]);
        $this->assertTrue($requests[0]->isForm());
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Basic '.base64_encode(RecordedTwilio::KEY_SID.':'.RecordedTwilio::KEY_SECRET)));
        $this->assertSame([
            'To' => RecordedTwilio::MOBILE,
            'MessagingServiceSid' => RecordedTwilio::SERVICE,
            'Body' => "Your card was declined\nUpdate it in the portal & try again <today>.",
            'StatusCallback' => TwilioHarness::CALL_ADDRESS,
            'ValidityPeriod' => '3600',
        ], $requests[0]->data(), 'Nothing is escaped, no sender is named, and the plugin\'s address takes the states.');
    }

    /**
     * A text with no subject is its text and an empty validity is four hours.
     */
    public function test_a_text_with_no_subject_is_its_text_and_an_empty_validity_is_four_hours(): void
    {
        $this->harness->plugin(['validitySeconds' => null])->send(new OutgoingMessage('message-2', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), '  ', 'The space is closed today.'));

        $data = $this->harness->twilio->requests()[0]->data();
        $this->assertSame(['The space is closed today.', '14400'], [$data['Body'], $data['ValidityPeriod']]);
    }

    /**
     * A number not in its full form another channel a shared place or a long text is refused before any call.
     */
    public function test_a_number_not_in_its_full_form_another_channel_a_shared_place_or_a_long_text_is_refused_before_any_call(): void
    {
        $plugin = $this->harness->plugin();
        $refused = [
            $plugin->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person('5550100001'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-2', MessageChannel::Text, MessageRecipient::person('+05550100001'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-3', MessageChannel::Text, MessageRecipient::person('+1 555 010 0001'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-4', MessageChannel::Text, MessageRecipient::person('+1234567890123456'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-5', MessageChannel::Email, MessageRecipient::person('member@example.org'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-6', MessageChannel::Text, MessageRecipient::destination('everyone'), null, 'Words.')),
            $plugin->send(new OutgoingMessage('m-7', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), 'A subject', str_repeat('a', 1591))),
        ];

        foreach ($refused as $at => $refusal) {
            $this->assertInstanceOf(Refusal::class, $refusal, "Case {$at}.");
            $this->assertSame(RefusalCode::ChannelUnsupported, $refusal->code, "Case {$at}.");
        }
        $this->assertSame([], $this->harness->twilio->requests());
        $this->assertInstanceOf(SentMessage::class, $plugin->send(new OutgoingMessage('m-8', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, str_repeat('é', 1600))), 'Exactly 1,600 characters is taken.');
    }

    /**
     * A number Twilio refuses has no working channel and names only its code.
     */
    public function test_a_number_twilio_refuses_has_no_working_channel_and_names_only_its_code(): void
    {
        $plugin = $this->harness->plugin();

        foreach ([RecordedTwilio::INVALID => '21211', RecordedTwilio::LANDLINE => '21614'] as $number => $code) {
            $refusal = $plugin->send(new OutgoingMessage('m-'.$code, MessageChannel::Text, MessageRecipient::person($number), null, 'Words.'));

            $this->assertInstanceOf(Refusal::class, $refusal);
            $this->assertSame(RefusalCode::ChannelUnsupported, $refusal->code);
            $this->assertStringContainsString($code, $refusal->devMessage);
            $this->assertStringNotContainsString('Phone Number', print_r($refusal, true));
            $this->assertStringNotContainsString(substr($number, 1), print_r($refusal, true));
        }
        $this->assertSame([], $this->harness->replies->stopped);
    }

    /**
     * A text too long for Twilio has no working channel.
     */
    public function test_a_text_too_long_for_twilio_has_no_working_channel(): void
    {
        $this->harness->twilio->refusal = [400, 21617];

        $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::ChannelUnsupported, $refusal->code);
    }

    /**
     * A number that opted out at Twilio tells the core a stop once and has no working channel.
     */
    public function test_a_number_that_opted_out_at_twilio_tells_the_core_a_stop_once_and_has_no_working_channel(): void
    {
        $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::OPTED_OUT), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::ChannelUnsupported, $refusal->code);
        $this->assertSame([[RecordedTwilio::OPTED_OUT], 1], [$this->harness->replies->stopped, $this->harness->replies->stopsHanded]);
        $this->assertStringNotContainsString(RecordedTwilio::OWN_WORDS, print_r($refusal, true));
    }

    /**
     * A number that opted out while the core cannot take the stop is answered with the core's refusal.
     */
    public function test_a_number_that_opted_out_while_the_core_cannot_take_the_stop_is_answered_with_the_core_s_refusal(): void
    {
        $this->harness->replies->refusing = true;

        $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::OPTED_OUT), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::Unavailable, $refusal->code, 'The text waits, and the stop is told again when it is sent again.');
    }

    /**
     * Too many calls at once is unavailable so the core tries again.
     */
    public function test_too_many_calls_at_once_is_unavailable_so_the_core_tries_again(): void
    {
        foreach ([[429, 20429], [400, 20429]] as $answer) {
            $this->harness->twilio->refusal = $answer;

            $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

            $this->assertInstanceOf(Refusal::class, $refusal);
            $this->assertSame(RefusalCode::Unavailable, $refusal->code);
            $this->assertStringContainsString('too many calls', $refusal->message);
        }
    }

    /**
     * A key Twilio refuses is unavailable and logged as an error naming no secret.
     */
    public function test_a_key_twilio_refuses_is_unavailable_and_logged_as_an_error_naming_no_secret(): void
    {
        $refusal = $this->harness->plugin(['apiKeySecret' => 'anotherSecretTheAccountNeverIssued'])->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::Unavailable, $refusal->code);
        $this->assertCount(1, $this->harness->log->messages('error'));
        $this->assertStringNotContainsString('anotherSecret', print_r($refusal, true).json_encode($this->harness->log->entries()));
    }

    /**
     * Twilio failing or answering what is not json is unavailable.
     */
    public function test_twilio_failing_or_answering_what_is_not_json_is_unavailable(): void
    {
        foreach ([[500, 20500], [503, null], [200, null]] as $answer) {
            $this->harness->twilio->refusal = $answer;

            $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

            $this->assertInstanceOf(Refusal::class, $refusal);
            $this->assertSame(RefusalCode::Unavailable, $refusal->code);
        }
    }

    /**
     * Any other refusal is unavailable naming the code's digits and never Twilio's words.
     */
    public function test_any_other_refusal_is_unavailable_naming_the_code_s_digits_and_never_twilio_s_words(): void
    {
        $this->harness->twilio->refusal = [400, 21606];

        $refusal = $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame([RefusalCode::Unavailable, 'Twilio did not take the text (error 21606).'], [$refusal->code, $refusal->message]);
        $this->assertStringNotContainsString('own words', print_r($refusal, true));
    }

    /**
     * Twilio out of reach is a time out.
     */
    public function test_twilio_out_of_reach_is_a_time_out(): void
    {
        $this->harness->twilio->unreachable = true;

        $this->expectException(PluginTimedOut::class);

        $this->harness->plugin()->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));
    }

    /**
     * Settings that are not complete are unavailable and nothing is called.
     */
    public function test_settings_that_are_not_complete_are_unavailable_and_nothing_is_called(): void
    {
        foreach (['accountSid' => null, 'apiKeySecret' => null, 'messagingServiceSid' => 'PN0123456789abcdef0123456789abcdef', 'callAddress' => 'http://server.example.org/calls', 'validitySeconds' => 36001] as $key => $value) {
            $refusal = $this->harness->plugin([$key => $value])->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));

            $this->assertInstanceOf(Refusal::class, $refusal);
            $this->assertSame([RefusalCode::Unavailable, [$key]], [$refusal->code, array_keys($refusal->fields)], $key);
        }
        $this->assertSame([], $this->harness->twilio->requests());
    }

    /**
     * The self test reads the service and says each thing it found.
     */
    public function test_the_self_test_reads_the_service_and_says_each_thing_it_found(): void
    {
        $passed = $this->harness->plugin()->selfTest();
        $this->harness->twilio->registered = false;
        $this->harness->twilio->inboundAddress = 'https://elsewhere.example.org/sms';
        $unregistered = $this->harness->plugin()->selfTest();

        $this->assertTrue($passed->passed);
        $this->assertSame('Twilio took the key and read the Messaging Service. The service says its sender is registered with the carriers. Its address for incoming messages is the plugin\'s.', $passed->detail);
        $this->assertTrue($unregistered->passed);
        $this->assertStringContainsString('does not say its sender is registered', $unregistered->detail);
        $this->assertStringContainsString('not the plugin\'s address', $unregistered->detail);
        $requests = $this->harness->twilio->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(['GET', TwilioApi::MESSAGING_ADDRESS.RecordedTwilio::SERVICE], [$requests[0]->method(), $requests[0]->url()], 'It reads, and changes nothing.');
    }

    /**
     * The self test says what is missing and what Twilio refused.
     */
    public function test_the_self_test_says_what_is_missing_and_what_twilio_refused(): void
    {
        $missing = $this->harness->plugin(['apiKeySid' => null])->selfTest();
        $this->assertSame([], $this->harness->twilio->requests(), 'Nothing is called without the key.');
        $refused = $this->harness->plugin(['apiKeySecret' => 'anotherSecretTheAccountNeverIssued'])->selfTest();
        $noCalls = $this->harness->plugin(['signingSecret' => null, 'validitySeconds' => 0])->selfTest();

        $this->assertFalse($missing->passed);
        $this->assertStringContainsString('API key\'s id', $missing->detail);
        $this->assertFalse($refused->passed);
        $this->assertStringContainsString('refused the API key', $refused->detail);
        $this->assertFalse($noCalls->passed);
        $this->assertStringContainsString('cannot be proven yet', $noCalls->detail);
        $this->assertStringContainsString('How long a text may wait', $noCalls->detail);
        $this->assertStringNotContainsString('anotherSecret', $refused->detail);
    }

    /**
     * It finds no accounts and keeps no answer of its own.
     */
    public function test_it_finds_no_accounts_and_keeps_no_answer_of_its_own(): void
    {
        $plugin = $this->harness->plugin();

        $this->assertNull($plugin->findAccountByEmail('member@example.org'));
        $plugin->send(new OutgoingMessage('message-9', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Words.'));
        $this->assertNull($this->harness->store->get('sent:message-9'), 'Nothing is written to the plugin\'s store.');
    }

    /**
     * A dump of the settings shows no secret.
     */
    public function test_a_dump_of_the_settings_shows_no_secret(): void
    {
        $dump = print_r(TwilioSettings::read(new PluginSettings(TwilioHarness::settings())), true);

        $this->assertStringNotContainsString(RecordedTwilio::KEY_SECRET, $dump);
        $this->assertStringNotContainsString(TwilioHarness::AUTH_TOKEN, $dump);
    }

    /**
     * Nothing of a text a number or a secret reaches the log.
     */
    public function test_nothing_of_a_text_a_number_or_a_secret_reaches_the_log(): void
    {
        $plugin = $this->harness->plugin();
        $plugin->send(new OutgoingMessage('m-1', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), 'Private subject', 'Private words.'));
        $plugin->send(new OutgoingMessage('m-2', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::OPTED_OUT), null, 'Private words.'));
        $this->harness->plugin(['apiKeySecret' => 'anotherSecretTheAccountNeverIssued'])->send(new OutgoingMessage('m-3', MessageChannel::Text, MessageRecipient::person(RecordedTwilio::MOBILE), null, 'Private words.'));
        $plugin->selfTest();

        $logged = (string) json_encode($this->harness->log->entries());
        foreach (['Private', '5550100001', '5550100004', RecordedTwilio::KEY_SECRET, 'anotherSecret', TwilioHarness::AUTH_TOKEN, RecordedTwilio::OWN_WORDS, 'Authenticate'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    /**
     * The plugin's manifest, as the registry reads it.
     */
    private static function manifest(): PluginManifest
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Twilio');
    }
}
