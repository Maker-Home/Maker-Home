<?php

declare(strict_types=1);

namespace Providers\SesEmail\Tests;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProviderSettings;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Services\Integrations\ProviderFolders;
use App\Support\Integrations\ProviderManifest;
use App\Support\Refusal;
use Providers\SesEmail\AmazonClients;
use Providers\SesEmail\SesSettings;
use Tests\Support\Integrations\Conformance\MessageTransportConformance;

/**
 * Email through Amazon SES (docs/design.md MSG-1, D157) passes the `messageTransport` conformance suite
 * with the abilities its manifest declares, and sends as SES's API reference documents SendEmail: one
 * raw message to one address, from the address and with the configuration set in the settings, signed
 * with the key in the settings for the region in the settings, and nothing taken from anywhere else.
 */
final class SesEmailTransportTest extends MessageTransportConformance
{
    /** The provider's world, fresh for each test. */
    private SesHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SesHarness;
    }

    /**
     * The provider, with complete settings.
     */
    #[\Override]
    protected function transport(): MessageTransport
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
     * An email address.
     *
     * @param  MessageChannel  $channel  The channel, which is email.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return 'someone@example.org';
    }

    /**
     * It reaches no shared place.
     */
    #[\Override]
    protected function sharedPlace(): string
    {
        return '';
    }

    /**
     * Its manifest fits the contracts and says it carries email and receives its notices.
     */
    public function test_its_manifest_fits_the_contracts_and_says_it_carries_email_and_receives_its_notices(): void
    {
        $manifest = self::manifest();

        $this->assertNull(ProviderFolders::unfit($manifest));
        $this->assertSame(Capability::MessageTransport, $manifest->capability);
        $this->assertSame([MessageTransportAbility::CarriesEmail, MessageTransportAbility::ReportsDeliveries], $this->abilities());
        $this->assertNotNull($manifest->webhookContractVersion);
        $this->assertTrue($manifest->setting('secretAccessKey')?->secret);
        $this->assertTrue($manifest->setting('accessKeyId')?->secret);
    }

    /**
     * A message is sent as SendEmail from the settings and answered with SES's id.
     */
    public function test_a_message_is_sent_as_sendemail_from_the_settings_and_answered_with_ses_s_id(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-1', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Your renewal', 'Plain words.', '<p>Plain words.</p>'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertSame('0100018f00000001-1a2b3c4d-5e6f-4a5b-8c9d-0e1f2a3b4c5d-000000', $sent->providerMessageId);
        $this->assertSame(1800000000, $sent->sentAt->getTimestamp());
        $requests = $this->harness->amazon->requestsTo('POST', '/v2/email/outbound-emails');
        $this->assertCount(1, $requests);
        $this->assertSame('email.us-east-1.amazonaws.com', $requests[0]->getUri()->getHost());
        $this->assertSame('https', $requests[0]->getUri()->getScheme());
        $this->assertStringContainsString('Credential='.SesHarness::KEY_ID.'/', $requests[0]->getHeaderLine('Authorization'));
        $this->assertStringContainsString('/us-east-1/ses/aws4_request', $requests[0]->getHeaderLine('Authorization'));
        $send = $this->harness->amazon->sends()[0];
        $this->assertSame('member-notices', $send['request']['ConfigurationSetName']);
        $this->assertSame(['ToAddresses' => ['someone@example.org']], $send['request']['Destination']);
        $this->assertStringContainsString('From: Notices <notices@example.org>', $send['raw']);
        $this->assertStringContainsString('To: someone@example.org', $send['raw']);
        $this->assertStringContainsString('Subject: Your renewal', $send['raw']);
        $this->assertStringContainsString('Auto-Submitted: auto-generated', $send['raw']);
        $this->assertStringContainsString('Plain words.', $send['raw']);
        $this->assertStringContainsString('<p>Plain words.</p>', $send['raw']);
    }

    /**
     * A subject or a name that carries a line break cannot add a header of its own to the message.
     */
    public function test_a_subject_or_a_from_name_with_a_line_break_adds_no_header(): void
    {
        $this->harness->transport()->send(new OutgoingMessage('message-h1', MessageChannel::Email, MessageRecipient::person('someone@example.org'), "A\r\nBcc: x@example.org", 'Text.'));
        $this->harness->transport(['fromAddress' => "Notices\r\nBcc: y@example.org <notices@example.org>"])->send(new OutgoingMessage('message-h2', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $sends = $this->harness->amazon->sends();
        foreach ($sends as $send) {
            [$headers] = explode("\r\n\r\n", $send['raw'], 2);
            $this->assertSame(1, preg_match_all('/^Subject:/mi', $headers), 'One Subject header.');
            $this->assertSame(0, preg_match('/^Bcc:/mi', $headers), 'No Bcc header.');
            $this->assertSame(['ToAddresses' => ['someone@example.org']], $send['request']['Destination'], 'Nobody else is sent it.');
        }
        $this->assertLessThanOrEqual(2, count($sends));
    }

    /**
     * A message with no html is sent as text alone.
     */
    public function test_a_message_with_no_html_is_sent_as_text_alone(): void
    {
        $this->harness->transport()->send(new OutgoingMessage('message-2', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Only text.'));

        $raw = $this->harness->amazon->sends()[0]['raw'];
        $this->assertStringContainsString('Content-Type: text/plain', $raw);
        $this->assertStringNotContainsString('text/html', $raw);
    }

    /**
     * Without a configuration set none is named.
     */
    public function test_without_a_configuration_set_none_is_named(): void
    {
        $this->harness->transport(['configurationSet' => null])->send(new OutgoingMessage('message-3', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertArrayNotHasKey('ConfigurationSetName', $this->harness->amazon->sends()[0]['request']);
    }

    /**
     * The provider keeps no answer of its own: the core records it and hands a message over once.
     */
    public function test_it_keeps_no_answer_of_its_own(): void
    {
        $sent = $this->harness->transport()->send(new OutgoingMessage('message-4', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertNull($this->harness->store->get('sent:message-4'), 'Nothing is written to the provider\'s store.');
    }

    /**
     * Without the key nothing is sent and nothing is called.
     */
    public function test_without_the_key_nothing_is_sent_and_nothing_is_called(): void
    {
        $refused = $this->harness->transport(['secretAccessKey' => null])->send(new OutgoingMessage('message-5', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame([], $this->harness->amazon->requests, 'The kit is never left to find credentials of its own.');
    }

    /**
     * A region that is not one is refused before any call.
     */
    public function test_a_region_that_is_not_one_is_refused_before_any_call(): void
    {
        $refused = $this->harness->transport(['region' => 'evil.example.org/'])->send(new OutgoingMessage('message-6', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['region'], array_keys($refused->fields));
        $this->assertSame([], $this->harness->amazon->requests);
    }

    /**
     * Another channel a shared place and an address that is not one have no working channel.
     */
    public function test_another_channel_a_shared_place_and_an_address_that_is_not_one_have_no_working_channel(): void
    {
        $transport = $this->harness->transport();

        $chat = $transport->send(new OutgoingMessage('message-7', MessageChannel::Chat, MessageRecipient::person('U0123ABCDEF'), null, 'Text.'));
        $place = $transport->send(new OutgoingMessage('message-8', MessageChannel::Email, MessageRecipient::place('members-list'), 'A notice', 'Text.'));
        $notAnAddress = $transport->send(new OutgoingMessage('message-9', MessageChannel::Email, MessageRecipient::person('not an address'), 'A notice', 'Text.'));

        foreach ([$chat, $place, $notAnAddress] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::NoWorkingChannel, $refused->code);
        }
        $this->assertSame([], $this->harness->amazon->requests);
    }

    /**
     * SES's rejections of a message answer for the account's own state, such as an identity not verified
     * or an account still in the sandbox, so the message waits and the fault is seen, and the member's
     * address is not blamed; the refusal carries nothing SES wrote.
     */
    public function test_a_message_ses_rejects_is_unavailable_and_the_refusal_carries_nothing_ses_wrote(): void
    {
        foreach (['MessageRejected', 'BadRequestException'] as $code) {
            $this->harness->amazon->sendRefusal = [400, $code];

            $refused = $this->harness->transport()->send(new OutgoingMessage('message-10', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Unavailable, $refused->code, "{$code} is the account's fault, not the recipient's.");
            $this->assertStringContainsString($code, $refused->message);
            $this->assertStringNotContainsString('someone@example.org', $refused->message.$refused->devMessage);
            $this->assertStringNotContainsString('not verified', $refused->message.$refused->devMessage);
        }
    }

    /**
     * A parameter SES refuses has no working channel.
     */
    public function test_a_parameter_ses_refuses_has_no_working_channel(): void
    {
        $this->harness->amazon->sendRefusal = [400, 'InvalidParameterValue'];

        $refused = $this->harness->transport()->send(new OutgoingMessage('message-12', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoWorkingChannel, $refused->code);
    }

    /**
     * A paused account is unavailable and names neither half of the key.
     */
    public function test_a_paused_account_is_unavailable_and_names_neither_half_of_the_key(): void
    {
        $this->harness->amazon->sendRefusal = [400, 'SendingPausedException'];

        $refused = $this->harness->transport()->send(new OutgoingMessage('message-11', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $text = $refused->message.$refused->devMessage.json_encode($refused->fields);
        $this->assertStringNotContainsString(SesHarness::SECRET, $text);
        $this->assertStringNotContainsString(SesHarness::KEY_ID, $text);
    }

    /**
     * Ses out of reach is a time out whose message names no secret.
     */
    public function test_ses_out_of_reach_is_a_time_out_whose_message_names_no_secret(): void
    {
        $this->harness->amazon->unreachable = true;

        try {
            $this->harness->transport()->send(new OutgoingMessage('message-12', MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'A notice', 'Text.'));
            $this->fail('An unreachable SES is a time-out.');
        } catch (ProviderTimedOut $timedOut) {
            $this->assertStringNotContainsString(SesHarness::SECRET, $timedOut->getMessage());
        }
        $this->assertCount(1 + AmazonClients::RETRIES, $this->harness->amazon->requests, 'A failed request is tried once more.');
    }

    /**
     * Its own test reads the account and says whether it is out of the sandbox.
     */
    public function test_its_own_test_reads_the_account_and_says_whether_it_is_out_of_the_sandbox(): void
    {
        $outcome = $this->harness->transport()->selfTest();

        $this->assertInstanceOf(SelfTestOutcome::class, $outcome);
        $this->assertTrue($outcome->passed);
        $this->assertStringContainsString('out of the sandbox', $outcome->detail);
        $this->assertStringContainsString('50000', $outcome->detail);
        $this->assertCount(1, $this->harness->amazon->requestsTo('GET', '/v2/email/account'));
        $this->assertSame([], $this->harness->amazon->sends(), 'Its own test sends nothing.');
        $this->assertStringContainsString('signing certificate was fetched', $outcome->detail);
        $this->assertSame([SigningKey::ADDRESS], $this->harness->key->fetched(), 'It fetches the certificate from the address set.');
    }

    /**
     * Its own test fails, and says why, when the signing certificate cannot be had from the address set,
     * and answers the checked call's refusal of the address as it is.
     */
    public function test_its_own_test_fails_when_the_signing_certificate_cannot_be_had(): void
    {
        $stale = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0000stale.pem';

        $missing = $this->harness->transport(['signingCertificateAddress' => $stale])->selfTest();
        $this->harness->outbound->refuse(SigningKey::ADDRESS);
        $refused = $this->harness->transport()->selfTest();

        $this->assertInstanceOf(SelfTestOutcome::class, $missing);
        $this->assertFalse($missing->passed, 'A notice would be refused for this address, so the test does not pass.');
        $this->assertStringContainsString('signing certificate could not be had', $missing->detail);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::AddressRefused, $refused->code);
    }

    /**
     * Its own test says what is missing without calling.
     */
    public function test_its_own_test_says_what_is_missing_without_calling(): void
    {
        $outcome = $this->harness->transport(['fromAddress' => null])->selfTest();
        $this->assertInstanceOf(SelfTestOutcome::class, $outcome);

        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('address messages come from', $outcome->detail);
        $this->assertSame([], $this->harness->amazon->requests);
    }

    /**
     * Its own test says when notices cannot be heard.
     */
    public function test_its_own_test_says_when_notices_cannot_be_heard(): void
    {
        $outcome = $this->harness->transport(['topicArn' => null])->selfTest();
        $this->assertInstanceOf(SelfTestOutcome::class, $outcome);

        $this->assertTrue($outcome->passed);
        $this->assertStringContainsString('Bounces and complaints cannot be heard yet', $outcome->detail);
    }

    /**
     * A dump of the settings shows no secret.
     */
    public function test_a_dump_of_the_settings_shows_no_secret(): void
    {
        $dump = print_r(SesSettings::read(new ProviderSettings(SesHarness::settings())), true);

        $this->assertStringNotContainsString(SesHarness::SECRET, $dump);
    }

    /**
     * The provider's manifest, as the registry reads it.
     */
    private static function manifest(): ProviderManifest
    {
        return ProviderManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'SesEmail');
    }
}
