<?php

declare(strict_types=1);

namespace Plugins\SesEmail\Tests;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Hooks\OutboundResponse;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugins\SesEmail\AmazonClients;
use Plugins\SesEmail\KeptNotice;
use Plugins\SesEmail\NoticeProof;
use Plugins\SesEmail\SigningCertificates;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The SES plugin's receiver (docs/design.md MSG-6, SEC-26) passes the `webhookReceiver` conformance
 * suite, and proves a notice as Amazon documents its notice service: signed under the certificate at
 * the address in the settings, which alone is fetched, from the topic in the settings, signed recently.
 * A bounce or a complaint reaches the core's taker of reports, one report for each address; a
 * subscription confirmation is proven by confirming it with Amazon.
 */
final class SesEmailReceiverTest extends WebhookReceiverConformance
{
    /** The plugin's world, fresh for each test. */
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
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->transport();
    }

    /**
     * A bounce of the record's message, signed by the topic's key.
     *
     * @param  string  $record  SES's id of the message.
     * @param  string  $callId  The notice's own id.
     * @param  \DateTimeImmutable  $at  When it arrives, a moment after it was signed.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->notice($this->harness->key->notification($callId, SigningKey::bounce($record, ['gone@example.org'], 'Permanent', $at), $at->modify('-2 seconds')), $at);
    }

    /**
     * The same bounce signed by a key that is not the topic's.
     *
     * @param  string  $record  SES's id of the message.
     * @param  string  $callId  The notice's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->notice($this->harness->key->notification($callId, SigningKey::bounce($record, ['gone@example.org'], 'Permanent', $at), $at->modify('-2 seconds'), new SigningKey), $at);
    }

    /**
     * A bounce of the record's message signed longer before it arrives than a notice may be.
     *
     * @param  string  $record  SES's id of the message.
     * @param  string  $callId  The notice's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signedAt = $at->modify('-'.(NoticeProof::MAXIMUM_AGE_SECONDS + 1).' seconds');

        return $this->notice($this->harness->key->notification($callId, SigningKey::bounce($record, ['gone@example.org'], 'Permanent', $signedAt), $signedAt), $at);
    }

    /**
     * A bounce of the record's message whose message was changed to name another one after it was signed.
     *
     * @param  string  $record  SES's id of the message.
     * @param  string  $callId  The notice's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = json_decode($this->harness->key->notification($callId, SigningKey::bounce($record, ['gone@example.org'], 'Permanent', $at), $at->modify('-2 seconds')), true);
        $this->assertIsArray($body);
        $body['Message'] = (string) json_encode(SigningKey::bounce($record.'-other', ['gone@example.org'], 'Permanent', $at), JSON_UNESCAPED_SLASHES);

        return $this->notice((string) json_encode($body), $at);
    }

    /**
     * A subscription confirmation with a token Amazon did not issue, which asking back refuses.
     *
     * @param  string  $record  The notice's own id.
     * @param  string  $callId  Unused: a confirmation's id is its record.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->notice($this->harness->key->confirmation('SubscriptionConfirmation', $record, 'a-guessed-token', $at->modify('-2 seconds')), $at);
    }

    /**
     * Amazon signs every notice: none carries no proof.
     *
     * @param  string  $record  The notice's own id.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * A subscription confirmation, signed, which is proven by asking Amazon back.
     *
     * @param  string  $record  The notice's own id, which a confirmation is ordered by.
     * @param  string  $callId  Unused: a confirmation's id is its record.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->confirmation($record, $at);
    }

    /**
     * A notice whose signature does not verify is refused at the door, so none is to be asked back.
     *
     * @param  string  $record  The notice's own id.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * Whether its manifest declares that it asks back, as the manifest says.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'SesEmail')->declares(WebhookReceiverAbility::VerifiesWithSender);
    }

    /**
     * Make Amazon fail the next asking back, out of reach or answering 503: its first request and each
     * time Amazon's kit tries it again.
     *
     * @param  bool  $unreachable  Whether it cannot be reached, as against answering 503.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->harness->amazon->failsNext = array_fill(0, AmazonClients::RETRIES + 1, $unreachable);
    }

    /**
     * A subscription confirmation, signed, that names an address on another host to visit.
     *
     * @param  string  $record  The notice's own id.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->notice($this->harness->key->confirmation('SubscriptionConfirmation', $record, RecordedAmazon::ISSUED_TOKEN, $at->modify('-2 seconds'), 'https://elsewhere.example.test/confirm'), $at);
    }

    /**
     * The host of each request made of Amazon's notice service, which asking back confirms with.
     *
     * @param  WebhookReceiver  $receiver  The plugin.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return array_map(static fn (RequestInterface $request): string => $request->getUri()->getHost(), $this->harness->amazon->requests);
    }

    /**
     * The notice service of the region in the settings.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return ['sns.'.SesHarness::settings()['region'].'.amazonaws.com'];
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
     * A subscription confirmation, signed by the topic's key, with the token Amazon issued.
     *
     * @param  string  $record  The notice's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    private function confirmation(string $record, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->notice($this->harness->key->confirmation('SubscriptionConfirmation', $record, RecordedAmazon::ISSUED_TOKEN, $at->modify('-2 seconds')), $at);
    }

    /**
     * Amazon names each notice by its own signed id.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * The reports the core has taken.
     *
     * @param  WebhookReceiver  $receiver  The plugin.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return implode(',', array_keys($this->harness->reports->reports));
    }

    /**
     * A permanent bounce reports each address for good with SES's id and moment.
     */
    public function test_a_permanent_bounce_reports_each_address_for_good_with_ses_s_id_and_moment(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-1', SigningKey::bounce('ses-message-1', ['gone@example.org', 'also-gone@example.org'], 'Permanent', $at->modify('-30 seconds')), $at), $at);

        $proof = $this->harness->transport()->verify($call);
        $processed = $this->harness->transport()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, 'ses-message-1'], [$proof->status, $proof->recordKey]);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $reports = array_values($this->harness->reports->reports);
        $this->assertCount(2, $reports, 'One report for each address the message was sent to.');
        $this->assertSame(['gone@example.org', 'also-gone@example.org'], array_map(static fn (DeliveryReport $report): string => $report->address, $reports));
        $this->assertSame('SES reported a bounce about one message, for 2 address(es).', $processed->summary);
        $this->assertSame(DeliveryReportType::Bounced, $reports[0]->type);
        $this->assertTrue($reports[0]->permanent);
        $this->assertSame('ses-message-1', $reports[0]->externalMessageId);
        $this->assertSame(1800000000 - 30, $reports[0]->at->getTimestamp());
        $this->assertStringNotContainsString('gone@example.org', $processed->summary);
    }

    /**
     * A notice is named by Amazon's own id for it, which its notice service sends again unchanged.
     */
    public function test_a_notice_is_named_by_amazon_s_own_id_for_it(): void
    {
        $proof = $this->harness->transport()->verify($this->genuineCall('ses-message-30', 'notice-30', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame('notice-30', $proof->eventId);
    }

    /**
     * A passing bounce is reported as not for good.
     */
    public function test_a_passing_bounce_is_reported_as_not_for_good(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-2', SigningKey::bounce('ses-message-2', ['full@example.org'], 'Transient', $at), $at), $at);

        $this->harness->transport()->handle($this->stored($call));

        $this->assertFalse(array_values($this->harness->reports->reports)[0]->permanent);
    }

    /**
     * A complaint from an identity's feedback notice is reported.
     */
    public function test_a_complaint_from_an_identity_s_feedback_notice_is_reported(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-3', SigningKey::complaint('ses-message-3', 'annoyed@example.org', $at), $at), $at);

        $this->harness->transport()->handle($this->stored($call));

        $report = array_values($this->harness->reports->reports)[0];
        $this->assertSame([DeliveryReportType::Complained, 'annoyed@example.org', true], [$report->type, $report->address, $report->permanent]);
    }

    /**
     * A bounce is reported for the address the message was sent to, not the final recipient its delivery
     * status notice names, which for an address that forwards is another.
     */
    public function test_a_bounce_is_reported_for_the_address_the_message_was_sent_to(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $bounce = SigningKey::bounce('ses-message-f', ['forwarded-to@elsewhere.example.org'], 'Permanent', $at);
        $bounce['mail']['destination'] = ['member@example.org'];
        $call = $this->notice($this->harness->key->notification('notice-f', $bounce, $at), $at);

        $this->harness->transport()->handle($this->stored($call));

        $this->assertSame(['member@example.org'], array_map(static fn (DeliveryReport $report): string => $report->address, array_values($this->harness->reports->reports)));
    }

    /**
     * A complaint whose feedback says the message is not spam reports nothing.
     */
    public function test_a_complaint_saying_the_message_is_not_spam_reports_nothing(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $complaint = SigningKey::complaint('ses-message-n', 'rescued@example.org', $at);
        $complaint['complaint']['complaintFeedbackType'] = 'not-spam';
        $call = $this->notice($this->harness->key->notification('notice-n', $complaint, $at), $at);

        $processed = $this->harness->transport()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame(0, $this->harness->reports->handed);
    }

    /**
     * The summary names the type of a notice from a fixed list, never with the notice's own words.
     */
    public function test_the_summary_names_a_type_from_a_fixed_list_and_never_with_the_notice_s_words(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $odd = SigningKey::delivery('ses-message-o', 'fine@example.org', $at);
        unset($odd['eventType']);
        $odd['eventType'] = 'Rendering Failure for fine@example.org '.str_repeat('x', 300);
        $call = $this->notice($this->harness->key->notification('notice-o', $odd, $at), $at);

        $processed = $this->harness->transport()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame('SES reported another type of event about one message, for 0 address(es).', $processed->summary);
    }

    /**
     * A delivery reports nothing.
     */
    public function test_a_delivery_reports_nothing(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-4', SigningKey::delivery('ses-message-4', 'fine@example.org', $at), $at), $at);

        $this->assertInstanceOf(WebhookResult::class, $this->harness->transport()->handle($this->stored($call)));
        $this->assertSame(0, $this->harness->reports->handed);
    }

    /**
     * When the core cannot take a report the call is refused so it holds its record.
     */
    public function test_when_the_core_cannot_take_a_report_the_call_is_refused_so_it_holds_its_record(): void
    {
        $this->harness->reports->refusing = true;
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-5', SigningKey::bounce('ses-message-5', ['gone@example.org'], 'Permanent', $at), $at), $at);

        $processed = $this->harness->transport()->handle($this->stored($call));

        $this->assertInstanceOf(Refusal::class, $processed);
        $this->assertSame(RefusalCode::Unavailable, $processed->code);
    }

    /**
     * A notice from another topic is refused without fetching anything.
     */
    public function test_a_notice_from_another_topic_is_refused_without_fetching_anything(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-6', SigningKey::bounce('ses-message-6', ['gone@example.org'], 'Permanent', $at), $at, null, 'arn:aws:sns:us-east-1:999999999999:someone-elses'), $at);

        $proof = $this->harness->transport()->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * A notice signed more than an hour before it arrives is refused.
     */
    public function test_a_notice_signed_more_than_an_hour_before_it_arrives_is_refused(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $signedAt = $at->modify('-'.(NoticeProof::MAXIMUM_AGE_SECONDS + 1).' seconds');
        $call = $this->notice($this->harness->key->notification('notice-7', SigningKey::bounce('ses-message-7', ['gone@example.org'], 'Permanent', $signedAt), $signedAt), $at);

        $proof = $this->harness->transport()->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertStringContainsString('recently', (string) $proof->reason);
    }

    /**
     * A notice from the topic signed with a certificate at another address of Amazon's form is answered
     * not now, so Amazon sends it again once the setting is corrected; an error giving both addresses is
     * logged once an hour at most; that address is never fetched; and an address of another form is
     * refused.
     */
    public function test_a_notice_signed_with_another_of_amazon_s_certificates_waits_and_is_reported_once_an_hour(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $other = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0000attacker.pem';
        $named = static function (string $messageId, string $address) use ($at): string {
            $body = json_decode((new SigningKey)->notification($messageId, SigningKey::bounce('ses-'.$messageId, ['gone@example.org'], 'Permanent', $at), $at), true);
            $body['SigningCertURL'] = $address;

            return (string) json_encode($body);
        };

        $first = $this->harness->transport()->verify($this->notice($named('notice-8', $other), $at));
        $second = $this->harness->transport()->verify($this->notice($named('notice-8b', $other), $at));
        $elsewhere = $this->harness->transport()->verify($this->notice($named('notice-8c', 'https://certificates.example.org/SimpleNotificationService-1.pem'), $at));
        $genuine = $this->harness->transport()->verify($this->genuineCall('ses-message-9', 'notice-9', $at));

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(Refusal::class, $proof);
            $this->assertSame(RefusalCode::Unavailable, $proof->code);
        }
        $errors = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors, 'The error is logged once within the hour, whatever the address.');
        $this->assertSame([SigningKey::ADDRESS, $other], [$errors[0]['context']['settingAddress'] ?? null, $errors[0]['context']['noticeAddress'] ?? null]);
        $this->assertInstanceOf(WebhookVerification::class, $elsewhere);
        $this->assertSame(WebhookVerificationStatus::Refused, $elsewhere->status);
        $this->assertInstanceOf(WebhookVerification::class, $genuine);
        $this->assertSame(WebhookVerificationStatus::Verified, $genuine->status);
        $this->assertSame([SigningKey::ADDRESS], $this->harness->key->fetched(), 'Only the address in the settings is fetched.');
    }

    /**
     * A notice whose signature fields are not of Amazon's form is refused before anything is fetched.
     *
     * @param  string  $field  The field.
     * @param  string|int|list<string>  $value  Its value.
     */
    #[DataProvider('malformedSignatures')]
    public function test_a_notice_whose_signature_is_not_of_amazon_s_form_is_refused_before_anything_is_fetched(string $field, string|int|array $value): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $body = json_decode($this->harness->key->notification('notice-m', SigningKey::bounce('ses-message-m', ['gone@example.org'], 'Permanent', $at), $at), true);
        $this->assertIsArray($body);
        $body[$field] = $value;

        $proof = $this->harness->transport()->verify($this->notice((string) json_encode($body), $at));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * Signature fields that are not of the form Amazon gives.
     *
     * @return array<string, array{0: string, 1: string|int|list<string>}>
     */
    public static function malformedSignatures(): array
    {
        return [
            'a signature that is a list' => ['Signature', []],
            'a signature that is a number' => ['Signature', 7],
            'a version that is a list' => ['SignatureVersion', ['2']],
            'a version there is not' => ['SignatureVersion', '3'],
        ];
    }

    /**
     * The certificate is fetched once for many notices, by plugins made afresh for each, and fetched
     * again when a signature fails under the one kept.
     */
    public function test_the_certificate_is_kept_for_later_notices_and_fetched_again_when_a_signature_fails_under_it(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        foreach (['k1', 'k2', 'k3'] as $id) {
            $proof = $this->harness->transport()->verify($this->genuineCall('ses-'.$id, 'notice-'.$id, $at));
            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        }
        $this->assertSame([SigningKey::ADDRESS], $this->harness->key->fetched(), 'One call out for three notices.');

        $forged = $this->harness->transport()->verify($this->forgedCall('ses-k4', 'notice-k4', $at));
        $forgedAgain = $this->harness->transport()->verify($this->forgedCall('ses-k5', 'notice-k5', $at));

        $this->assertInstanceOf(WebhookVerification::class, $forged);
        $this->assertSame(WebhookVerificationStatus::Refused, $forged->status);
        $this->assertInstanceOf(WebhookVerification::class, $forgedAgain);
        $this->assertSame(WebhookVerificationStatus::Refused, $forgedAgain->status);
        $this->assertSame([SigningKey::ADDRESS, SigningKey::ADDRESS], $this->harness->key->fetched(), 'A failed signature fetches the certificate again, once in ten minutes.');
    }

    /**
     * A certificate address that is not Amazon's is never fetched and nothing can be told.
     */
    public function test_a_certificate_address_that_is_not_amazon_s_is_never_fetched_and_nothing_can_be_told(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $elsewhere = 'https://certificates.example.org/SimpleNotificationService-1.pem';
        $body = json_decode($this->harness->key->notification('notice-10', SigningKey::bounce('ses-message-10', ['gone@example.org'], 'Permanent', $at), $at), true);
        $this->assertIsArray($body);
        $body['SigningCertURL'] = $elsewhere;

        $proof = $this->harness->transport(['signingCertificateAddress' => $elsewhere])->verify($this->notice((string) json_encode($body), $at));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * An answer at the certificate's address that is not a certificate, one too large to be one, or no
     * answer at all, is a certificate that cannot be had now: the notice waits, and nothing throws.
     *
     * @param  OutboundResponse  $answer  What the address answers.
     */
    #[DataProvider('answersThatAreNoCertificate')]
    public function test_an_answer_that_is_no_certificate_means_the_notice_cannot_be_proven_now(OutboundResponse $answer): void
    {
        $this->harness->outbound->serveAnswer(SigningKey::ADDRESS, $answer);

        $proof = $this->harness->transport()->verify($this->genuineCall('ses-message-21', 'notice-21', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * Answers that are not a certificate.
     *
     * @return array<string, array{OutboundResponse}>
     */
    public static function answersThatAreNoCertificate(): array
    {
        $pem = "-----BEGIN CERTIFICATE-----\n".str_repeat(base64_encode(random_bytes(48))."\n", 10)."-----END CERTIFICATE-----\n";

        return [
            'text that is not a certificate' => [new OutboundResponse(200, null, 'This is not a certificate.')],
            'a block shaped like one that does not read' => [new OutboundResponse(200, null, $pem)],
            'an answer too large' => [new OutboundResponse(200, null, str_repeat('A', SigningCertificates::MAXIMUM_BYTES + 1))],
            'no answer' => [new OutboundResponse(null, 'noAnswer')],
        ];
    }

    /**
     * While the certificate cannot be fetched, a burst of notices makes one call out, not one each, and a
     * signature that fails then fetches nothing more.
     */
    public function test_a_failed_fetch_is_not_repeated_for_every_notice(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $this->harness->outbound->serve(SigningKey::ADDRESS, 'Service unavailable', 503);

        foreach (['f1', 'f2', 'f3'] as $id) {
            $proof = $this->harness->transport()->verify($this->genuineCall('ses-'.$id, 'notice-'.$id, $at));
            $this->assertInstanceOf(Refusal::class, $proof);
            $this->assertSame(RefusalCode::Unavailable, $proof->code);
        }

        $this->assertSame([SigningKey::ADDRESS], $this->harness->key->fetched(), 'One call out while the fetch fails.');
    }

    /**
     * A fetch made fresh because a signature failed is not repeated for every notice whose signature fails,
     * even when that fetch fails.
     */
    public function test_a_failed_fresh_fetch_is_not_repeated_for_every_failed_signature(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $proof = $this->harness->transport()->verify($this->genuineCall('ses-g1', 'notice-g1', $at));
        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->harness->outbound->serve(SigningKey::ADDRESS, 'Service unavailable', 503);

        $this->harness->transport()->verify($this->forgedCall('ses-g2', 'notice-g2', $at));
        $this->harness->transport()->verify($this->forgedCall('ses-g3', 'notice-g3', $at));

        $this->assertSame([SigningKey::ADDRESS, SigningKey::ADDRESS], $this->harness->key->fetched(), 'The kept one, and one fresh fetch.');
    }

    /**
     * A host that names a region of Amazon's form but of any length is not Amazon's, so the address a
     * notice names is bounded before it is ever logged; Amazon's own regions are.
     */
    public function test_only_an_address_with_a_region_of_amazon_s_own_size_is_amazon_s(): void
    {
        foreach (['us-east-1', 'eu-central-1', 'ap-southeast-2', 'us-gov-west-1'] as $region) {
            $this->assertTrue(SigningCertificates::isAmazons("https://sns.{$region}.amazonaws.com/SimpleNotificationService-abc123.pem"), $region);
        }
        $this->assertTrue(SigningCertificates::isAmazons('https://sns.cn-north-1.amazonaws.com.cn/SimpleNotificationService-abc123.pem'));
        $long = 'https://sns.us-'.str_repeat('padding-', 40).'east-1.amazonaws.com/SimpleNotificationService-abc123.pem';
        $this->assertFalse(SigningCertificates::isAmazons($long));
        $this->assertFalse(SigningCertificates::isAmazons('https://sns.us-'.str_repeat('a', 300).'-1.amazonaws.com/SimpleNotificationService-abc123.pem'));

        $body = json_decode($this->harness->key->notification('notice-22', SigningKey::bounce('ses-message-22', ['gone@example.org'], 'Permanent', new \DateTimeImmutable('@1800000000')), new \DateTimeImmutable('@1800000000')), true);
        $this->assertIsArray($body);
        $body['SigningCertURL'] = $long;
        $proof = $this->harness->transport()->verify($this->notice((string) json_encode($body), new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'), 'Nothing of it is logged.');
    }

    /**
     * A certificate address the checked call refuses is never fetched.
     */
    public function test_a_certificate_address_the_checked_call_refuses_is_never_fetched(): void
    {
        $this->harness->outbound->refuse(SigningKey::ADDRESS);

        $proof = $this->harness->transport()->verify($this->genuineCall('ses-message-11', 'notice-11', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * Without the topic in the settings nothing can be told.
     */
    public function test_without_the_topic_in_the_settings_nothing_can_be_told(): void
    {
        $proof = $this->harness->transport(['topicArn' => null])->verify($this->genuineCall('ses-message-12', 'notice-12', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A body that is not a notice is refused.
     */
    public function test_a_body_that_is_not_a_notice_is_refused(): void
    {
        $proof = $this->harness->transport()->verify($this->notice('{"hello": "world"}', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * Asking back confirms the subscription with Amazon using the key in the settings.
     */
    public function test_asking_back_confirms_the_subscription_with_amazon_using_the_key_in_the_settings(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->stored($this->confirmation('confirmation-1', $at));

        $proof = $this->harness->transport()->verifyWithSender($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $confirm = $this->harness->amazon->requestsTo('POST', '/')[0];
        $this->assertSame('sns.us-east-1.amazonaws.com', $confirm->getUri()->getHost());
        parse_str((string) $confirm->getBody(), $form);
        $this->assertSame(['Action' => 'ConfirmSubscription', 'Version' => '2010-03-31', 'TopicArn' => SigningKey::TOPIC, 'Token' => RecordedAmazon::ISSUED_TOKEN, 'AuthenticateOnUnsubscribe' => 'true'], $form);
        $this->assertStringContainsString('Credential='.SesHarness::KEY_ID.'/', $confirm->getHeaderLine('Authorization'));
        $this->assertSame([], array_filter($this->harness->amazon->requests, static fn (RequestInterface $request): bool => str_contains((string) $request->getUri(), 'Action=ConfirmSubscription&TopicArn')), 'The SubscribeURL the notice names is never visited.');
    }

    /**
     * A subscription confirmation whose signature verified is asked back as one that is signed, so the
     * door stores it whatever the count of unproven calls from its address.
     */
    public function test_a_signed_subscription_confirmation_is_asked_back_as_one_whose_signature_verified(): void
    {
        $proof = $this->harness->transport()->verify($this->confirmation('confirmation-5', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::VerifyWithSender, true], [$proof->status, $proof->signed]);
    }

    /**
     * A token Amazon did not issue is refused when asked back.
     */
    public function test_a_token_amazon_did_not_issue_is_refused_when_asked_back(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->stored($this->notice($this->harness->key->confirmation('SubscriptionConfirmation', 'confirmation-2', 'a-guessed-token', $at), $at));

        $proof = $this->harness->transport()->verifyWithSender($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * Amazon out of reach when asked back holds the call.
     */
    public function test_amazon_out_of_reach_when_asked_back_holds_the_call(): void
    {
        $this->harness->amazon->unreachable = true;
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->verifyWithSender($this->stored($this->confirmation('confirmation-3', $at)));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A notification is never asked back.
     */
    public function test_a_notification_is_never_asked_back(): void
    {
        $proof = $this->harness->transport()->verifyWithSender($this->stored($this->genuineCall('ses-message-13', 'notice-13', new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->amazon->requests);
    }

    /**
     * The end of the subscription is proven and warned of.
     */
    public function test_the_end_of_the_subscription_is_proven_and_warned_of(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->confirmation('UnsubscribeConfirmation', 'unsubscribe-1', RecordedAmazon::ISSUED_TOKEN, $at), $at);

        $proof = $this->harness->transport()->verify($call);
        $processed = $this->harness->transport()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertTrue($this->harness->log->has('warning', 'The notice topic\'s subscription has ended'));
    }

    /**
     * Nothing of a notice or a secret reaches the log.
     */
    public function test_nothing_of_a_notice_or_a_secret_reaches_the_log(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();
        $transport->verifyWithSender($this->stored($this->confirmation('confirmation-4', $at)));
        $transport->handle($this->stored($this->genuineCall('ses-message-14', 'notice-14', $at)));

        $logged = (string) json_encode($this->harness->log->entries());
        foreach ([RecordedAmazon::ISSUED_TOKEN, 'gone@example.org', SesHarness::SECRET, SesHarness::KEY_ID] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    /**
     * A notice as it arrives at the door, with the headers Amazon sends.
     *
     * @param  string  $body  The body.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    private function notice(string $body, \DateTimeImmutable $at): IncomingWebhook
    {
        $data = json_decode($body, true);
        $type = is_array($data) && is_string($data['Type'] ?? null) ? $data['Type'] : 'Notification';

        return new IncomingWebhook($body, 'text/plain; charset=UTF-8', [
            'x-amz-sns-message-type' => $type,
            'x-amz-sns-message-id' => is_array($data) && is_string($data['MessageId'] ?? null) ? $data['MessageId'] : '',
            'x-amz-sns-topic-arn' => SigningKey::TOPIC,
            'user-agent' => 'Amazon Simple Notification Service Agent',
        ], $at);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    private function stored(IncomingWebhook $call): IncomingWebhook
    {
        return new IncomingWebhook(KeptNotice::of($call), $call->contentType, [], $call->receivedAt);
    }

    /**
     * Amazon signs every notice, so each is proven at the door.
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
}
