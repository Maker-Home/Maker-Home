<?php

declare(strict_types=1);

namespace Providers\SesEmail\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\DeliveryReportKind;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use Providers\SesEmail\NoticeProof;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The SES provider's receiver (docs/design.md MSG-6, SEC-26) passes the `webhookReceiver` conformance
 * suite, and proves a notice as Amazon documents its notice service: signed under the certificate at
 * the address in the settings, which alone is fetched, from the topic in the settings, signed recently.
 * A bounce or a complaint reaches the core's taker of reports, one report for each address; a
 * subscription confirmation is proven by confirming it with Amazon.
 */
final class SesEmailReceiverTest extends WebhookReceiverConformance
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
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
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
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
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
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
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
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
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
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->notice($this->harness->key->confirmation('SubscriptionConfirmation', $record, 'a-guessed-token', $at->modify('-2 seconds')), $at);
    }

    /**
     * A subscription confirmation, which is proven by asking Amazon back.
     *
     * @param  string  $record  The notice's own id, which a confirmation is ordered by.
     * @param  string  $callId  Unused: a confirmation's id is its record.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->notice($this->harness->key->confirmation('SubscriptionConfirmation', $record, RecordedAmazon::ISSUED_TOKEN, $at->modify('-2 seconds')), $at);
    }

    /**
     * The reports the core has taken.
     *
     * @param  WebhookReceiver  $receiver  The provider.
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

        $proof = $this->harness->transport()->prove($call);
        $processed = $this->harness->transport()->process($this->stored($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, 'ses-message-1'], [$proof->verdict, $proof->recordKey]);
        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $reports = array_values($this->harness->reports->reports);
        $this->assertCount(2, $reports, 'One report for each address the message was sent to.');
        $this->assertSame(['gone@example.org', 'also-gone@example.org'], array_map(static fn (DeliveryReport $report): string => $report->address, $reports));
        $this->assertSame('SES reported a bounce about one message, for 2 address(es).', $processed->summary);
        $this->assertSame(DeliveryReportKind::Bounced, $reports[0]->kind);
        $this->assertTrue($reports[0]->permanent);
        $this->assertSame('ses-message-1', $reports[0]->providerMessageId);
        $this->assertSame(1800000000 - 30, $reports[0]->at->getTimestamp());
        $this->assertStringNotContainsString('gone@example.org', $processed->summary);
    }

    /**
     * A passing bounce is reported as not for good.
     */
    public function test_a_passing_bounce_is_reported_as_not_for_good(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-2', SigningKey::bounce('ses-message-2', ['full@example.org'], 'Transient', $at), $at), $at);

        $this->harness->transport()->process($this->stored($call));

        $this->assertFalse(array_values($this->harness->reports->reports)[0]->permanent);
    }

    /**
     * A complaint from an identity's feedback notice is reported.
     */
    public function test_a_complaint_from_an_identity_s_feedback_notice_is_reported(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-3', SigningKey::complaint('ses-message-3', 'annoyed@example.org', $at), $at), $at);

        $this->harness->transport()->process($this->stored($call));

        $report = array_values($this->harness->reports->reports)[0];
        $this->assertSame([DeliveryReportKind::Complained, 'annoyed@example.org', true], [$report->kind, $report->address, $report->permanent]);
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

        $this->harness->transport()->process($this->stored($call));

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

        $processed = $this->harness->transport()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame(0, $this->harness->reports->handed);
    }

    /**
     * The summary names the kind of a notice from a fixed list, never with the notice's own words.
     */
    public function test_the_summary_names_a_kind_from_a_fixed_list_and_never_with_the_notice_s_words(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $odd = SigningKey::delivery('ses-message-o', 'fine@example.org', $at);
        unset($odd['eventType']);
        $odd['eventType'] = 'Rendering Failure for fine@example.org '.str_repeat('x', 300);
        $call = $this->notice($this->harness->key->notification('notice-o', $odd, $at), $at);

        $processed = $this->harness->transport()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame('SES reported another kind of event about one message, for 0 address(es).', $processed->summary);
    }

    /**
     * A delivery reports nothing.
     */
    public function test_a_delivery_reports_nothing(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->notification('notice-4', SigningKey::delivery('ses-message-4', 'fine@example.org', $at), $at), $at);

        $this->assertInstanceOf(ProcessedCall::class, $this->harness->transport()->process($this->stored($call)));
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

        $processed = $this->harness->transport()->process($this->stored($call));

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

        $proof = $this->harness->transport()->prove($call);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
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

        $proof = $this->harness->transport()->prove($call);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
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

        $first = $this->harness->transport()->prove($this->notice($named('notice-8', $other), $at));
        $second = $this->harness->transport()->prove($this->notice($named('notice-8b', $other), $at));
        $elsewhere = $this->harness->transport()->prove($this->notice($named('notice-8c', 'https://certificates.example.org/SimpleNotificationService-1.pem'), $at));
        $genuine = $this->harness->transport()->prove($this->genuineCall('ses-message-9', 'notice-9', $at));

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(Refusal::class, $proof);
            $this->assertSame(RefusalCode::Unavailable, $proof->code);
        }
        $errors = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors, 'The error is logged once within the hour, whatever the address.');
        $this->assertSame([SigningKey::ADDRESS, $other], [$errors[0]['context']['settingAddress'] ?? null, $errors[0]['context']['noticeAddress'] ?? null]);
        $this->assertInstanceOf(CallProof::class, $elsewhere);
        $this->assertSame(CallProofVerdict::Refused, $elsewhere->verdict);
        $this->assertInstanceOf(CallProof::class, $genuine);
        $this->assertSame(CallProofVerdict::Proven, $genuine->verdict);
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

        $proof = $this->harness->transport()->prove($this->notice((string) json_encode($body), $at));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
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
     * The certificate is fetched once for many notices, by providers made afresh for each, and fetched
     * again when a signature fails under the one kept.
     */
    public function test_the_certificate_is_kept_for_later_notices_and_fetched_again_when_a_signature_fails_under_it(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        foreach (['k1', 'k2', 'k3'] as $id) {
            $proof = $this->harness->transport()->prove($this->genuineCall('ses-'.$id, 'notice-'.$id, $at));
            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        }
        $this->assertSame([SigningKey::ADDRESS], $this->harness->key->fetched(), 'One call out for three notices.');

        $forged = $this->harness->transport()->prove($this->forgedCall('ses-k4', 'notice-k4', $at));
        $forgedAgain = $this->harness->transport()->prove($this->forgedCall('ses-k5', 'notice-k5', $at));

        $this->assertInstanceOf(CallProof::class, $forged);
        $this->assertSame(CallProofVerdict::Refused, $forged->verdict);
        $this->assertInstanceOf(CallProof::class, $forgedAgain);
        $this->assertSame(CallProofVerdict::Refused, $forgedAgain->verdict);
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

        $proof = $this->harness->transport(['signingCertificateAddress' => $elsewhere])->prove($this->notice((string) json_encode($body), $at));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * A certificate address the checked call refuses is never fetched.
     */
    public function test_a_certificate_address_the_checked_call_refuses_is_never_fetched(): void
    {
        $this->harness->outbound->refuse(SigningKey::ADDRESS);

        $proof = $this->harness->transport()->prove($this->genuineCall('ses-message-11', 'notice-11', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
        $this->assertSame([], $this->harness->key->fetched());
    }

    /**
     * Without the topic in the settings nothing can be told.
     */
    public function test_without_the_topic_in_the_settings_nothing_can_be_told(): void
    {
        $proof = $this->harness->transport(['topicArn' => null])->prove($this->genuineCall('ses-message-12', 'notice-12', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A body that is not a notice is refused.
     */
    public function test_a_body_that_is_not_a_notice_is_refused(): void
    {
        $proof = $this->harness->transport()->prove($this->notice('{"hello": "world"}', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
    }

    /**
     * Asking back confirms the subscription with Amazon using the key in the settings.
     */
    public function test_asking_back_confirms_the_subscription_with_amazon_using_the_key_in_the_settings(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->stored($this->unsignedCall('confirmation-1', 'unused', $at));

        $proof = $this->harness->transport()->askBack($call);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        $confirm = $this->harness->amazon->requestsTo('POST', '/')[0];
        $this->assertSame('sns.us-east-1.amazonaws.com', $confirm->getUri()->getHost());
        parse_str((string) $confirm->getBody(), $form);
        $this->assertSame(['Action' => 'ConfirmSubscription', 'Version' => '2010-03-31', 'TopicArn' => SigningKey::TOPIC, 'Token' => RecordedAmazon::ISSUED_TOKEN, 'AuthenticateOnUnsubscribe' => 'true'], $form);
        $this->assertStringContainsString('Credential='.SesHarness::KEY_ID.'/', $confirm->getHeaderLine('Authorization'));
        $this->assertSame([], array_filter($this->harness->amazon->requests, static fn (RequestInterface $request): bool => str_contains((string) $request->getUri(), 'Action=ConfirmSubscription&TopicArn')), 'The SubscribeURL the notice names is never visited.');
    }

    /**
     * A token Amazon did not issue is refused when asked back.
     */
    public function test_a_token_amazon_did_not_issue_is_refused_when_asked_back(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->stored($this->notice($this->harness->key->confirmation('SubscriptionConfirmation', 'confirmation-2', 'a-guessed-token', $at), $at));

        $proof = $this->harness->transport()->askBack($call);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
    }

    /**
     * Amazon out of reach when asked back holds the call.
     */
    public function test_amazon_out_of_reach_when_asked_back_holds_the_call(): void
    {
        $this->harness->amazon->unreachable = true;
        $at = new \DateTimeImmutable('@1800000000');

        $proof = $this->harness->transport()->askBack($this->stored($this->unsignedCall('confirmation-3', 'unused', $at)));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A notification is never asked back.
     */
    public function test_a_notification_is_never_asked_back(): void
    {
        $proof = $this->harness->transport()->askBack($this->stored($this->genuineCall('ses-message-13', 'notice-13', new \DateTimeImmutable('@1800000000'))));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertSame([], $this->harness->amazon->requests);
    }

    /**
     * The end of the subscription is proven and warned of.
     */
    public function test_the_end_of_the_subscription_is_proven_and_warned_of(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->notice($this->harness->key->confirmation('UnsubscribeConfirmation', 'unsubscribe-1', RecordedAmazon::ISSUED_TOKEN, $at), $at);

        $proof = $this->harness->transport()->prove($call);
        $processed = $this->harness->transport()->process($this->stored($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertTrue($this->harness->log->has('warning', 'The notice topic\'s subscription has ended'));
    }

    /**
     * Nothing of a notice or a secret reaches the log.
     */
    public function test_nothing_of_a_notice_or_a_secret_reaches_the_log(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $transport = $this->harness->transport();
        $transport->askBack($this->stored($this->unsignedCall('confirmation-4', 'unused', $at)));
        $transport->process($this->stored($this->genuineCall('ses-message-14', 'notice-14', $at)));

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
    private function notice(string $body, \DateTimeImmutable $at): IncomingCall
    {
        $data = json_decode($body, true);
        $type = is_array($data) && is_string($data['Type'] ?? null) ? $data['Type'] : 'Notification';

        return new IncomingCall($body, 'text/plain; charset=UTF-8', [
            'x-amz-sns-message-type' => $type,
            'x-amz-sns-message-id' => is_array($data) && is_string($data['MessageId'] ?? null) ? $data['MessageId'] : '',
            'x-amz-sns-topic-arn' => SigningKey::TOPIC,
            'user-agent' => 'Amazon Simple Notification Service Agent',
        ], $at);
    }

    /**
     * A call as it is stored: its body and its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    private function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);
    }
}
