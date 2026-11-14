<?php

declare(strict_types=1);

namespace Plugins\SesEmail\Tests;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * A signing key and its certificate, made for one test run, standing for the one Amazon's notice service
 * signs a topic's notices with: notices are built in the shape Amazon documents, with every field it
 * gives, and signed as it signs them (signature version 2, SHA-256 over the documented string to sign).
 * The certificate is served at its address by the faked checked call out, which keeps every fetch.
 */
final class SigningKey
{
    /** The address the certificate is served at, of the form Amazon gives. */
    public const string ADDRESS = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-9c6465fa7f48f5cacd23014631ec1136.pem';

    /** The topic the notices come from. */
    public const string TOPIC = 'arn:aws:sns:us-east-1:123456789012:mail-feedback';

    /** The private key. */
    private \OpenSSLAsymmetricKey $key;

    /** The certificate, as PEM text. */
    public readonly string $certificate;

    /** The checked call out, faked to serve the certificate. */
    public readonly FakeOutboundHttp $outbound;

    /**
     * Make a key and a certificate for it, and serve the certificate.
     *
     * @throws \RuntimeException When OpenSSL cannot make them.
     */
    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new \RuntimeException('OpenSSL could not make a test key.');
        }
        $request = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);
        $signed = $request === false || $request === true ? false : openssl_csr_sign($request, null, $key, 1);
        if ($signed === false || ! openssl_x509_export($signed, $pem)) {
            throw new \RuntimeException('OpenSSL could not make a test certificate.');
        }
        $this->key = $key;
        $this->certificate = $pem;
        $this->outbound = new FakeOutboundHttp;
        $this->outbound->serve(self::ADDRESS, $pem);
    }

    /**
     * The addresses fetched, in order.
     *
     * @return list<string>
     */
    public function fetched(): array
    {
        return $this->outbound->fetched;
    }

    /**
     * A notification from the topic, carrying SES's notice as its text.
     *
     * @param  string  $messageId  The notice's own id.
     * @param  array<string, mixed>  $text  SES's notice, as JSON.
     * @param  \DateTimeImmutable  $at  When it was signed.
     * @param  ?self  $signer  The key it is signed with; this one when null.
     * @param  string  $topic  The topic it says it is from.
     * @return string The body, as it is posted.
     */
    public function notification(string $messageId, array $text, \DateTimeImmutable $at, ?self $signer = null, string $topic = self::TOPIC): string
    {
        return $this->signed([
            'Type' => 'Notification',
            'MessageId' => $messageId,
            'TopicArn' => $topic,
            'Message' => (string) json_encode($text, JSON_UNESCAPED_SLASHES),
            'Timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
            'SignatureVersion' => '2',
            'SigningCertURL' => self::ADDRESS,
            'UnsubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=Unsubscribe&SubscriptionArn='.self::TOPIC.':5e2f',
        ], $signer ?? $this);
    }

    /**
     * A subscription confirmation for the topic, or the confirmation that a subscription ended.
     *
     * @param  string  $type  `SubscriptionConfirmation` or `UnsubscribeConfirmation`.
     * @param  string  $messageId  The notice's own id.
     * @param  string  $token  The token it carries.
     * @param  \DateTimeImmutable  $at  When it was signed.
     * @param  ?string  $subscribeUrl  The address the confirmation names to visit; Amazon's own unless given.
     * @return string The body, as it is posted.
     */
    public function confirmation(string $type, string $messageId, string $token, \DateTimeImmutable $at, ?string $subscribeUrl = null): string
    {
        return $this->signed([
            'Type' => $type,
            'MessageId' => $messageId,
            'Token' => $token,
            'TopicArn' => self::TOPIC,
            'Message' => 'You have chosen to subscribe to the topic '.self::TOPIC.".\nTo confirm the subscription, visit the SubscribeURL included in this message.",
            'SubscribeURL' => $subscribeUrl ?? 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn='.self::TOPIC.'&Token='.$token,
            'Timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
            'SignatureVersion' => '2',
            'SigningCertURL' => self::ADDRESS,
        ], $this);
    }

    /**
     * SES's notice of a bounce, as a configuration set's event destination publishes it.
     *
     * @param  string  $sesMessageId  SES's id of the message.
     * @param  list<string>  $addresses  The addresses it bounced at.
     * @param  string  $bounceType  `Permanent`, `Transient` or `Undetermined`.
     * @param  \DateTimeImmutable  $at  When it bounced.
     * @return array<string, mixed>
     */
    public static function bounce(string $sesMessageId, array $addresses, string $bounceType, \DateTimeImmutable $at): array
    {
        return [
            'eventType' => 'Bounce',
            'bounce' => [
                'feedbackId' => '0100017e-feedback-000000',
                'bounceType' => $bounceType,
                'bounceSubType' => $bounceType === 'Permanent' ? 'General' : 'MailboxFull',
                'bouncedRecipients' => array_map(static fn (string $address): array => ['emailAddress' => $address, 'action' => 'failed', 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown'], $addresses),
                'timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
                'reportingMTA' => 'dsn; e226-55.smtp-out.us-east-1.amazonses.com',
            ],
            'mail' => self::mail($sesMessageId, $addresses, $at),
        ];
    }

    /**
     * SES's notice of a complaint, as an identity's feedback notice gives it.
     *
     * @param  string  $sesMessageId  SES's id of the message.
     * @param  string  $address  The address that complained.
     * @param  \DateTimeImmutable  $at  When it complained.
     * @return array<string, mixed>
     */
    public static function complaint(string $sesMessageId, string $address, \DateTimeImmutable $at): array
    {
        return [
            'notificationType' => 'Complaint',
            'complaint' => [
                'feedbackId' => '0100017e-complaint-000000',
                'complaintSubType' => null,
                'complainedRecipients' => [['emailAddress' => $address]],
                'timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
                'userAgent' => 'Mail feedback loop',
                'complaintFeedbackType' => 'abuse',
            ],
            'mail' => self::mail($sesMessageId, [$address], $at),
        ];
    }

    /**
     * SES's notice that a message was delivered.
     *
     * @param  string  $sesMessageId  SES's id of the message.
     * @param  string  $address  Where it was delivered.
     * @param  \DateTimeImmutable  $at  When.
     * @return array<string, mixed>
     */
    public static function delivery(string $sesMessageId, string $address, \DateTimeImmutable $at): array
    {
        return [
            'eventType' => 'Delivery',
            'delivery' => ['timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'), 'processingTimeMillis' => 546, 'recipients' => [$address], 'smtpResponse' => '250 ok', 'reportingMTA' => 'a8-70.smtp-out.amazonses.com'],
            'mail' => self::mail($sesMessageId, [$address], $at),
        ];
    }

    /**
     * The `mail` object of SES's notices.
     *
     * @param  string  $sesMessageId  SES's id of the message.
     * @param  list<string>  $addresses  Its recipients.
     * @param  \DateTimeImmutable  $at  About when it was sent.
     * @return array<string, mixed>
     */
    private static function mail(string $sesMessageId, array $addresses, \DateTimeImmutable $at): array
    {
        return [
            'timestamp' => $at->modify('-1 minute')->format('Y-m-d\TH:i:s.v\Z'),
            'source' => 'Notices <notices@example.org>',
            'sourceArn' => 'arn:aws:ses:us-east-1:123456789012:identity/example.org',
            'sendingAccountId' => '123456789012',
            'messageId' => $sesMessageId,
            'destination' => $addresses,
            'headersTruncated' => false,
            'tags' => ['ses:configuration-set' => ['member-notices']],
        ];
    }

    /**
     * A notice signed with a key, as JSON.
     *
     * @param  array<string, string>  $notice  The notice without its signature.
     * @param  self  $signer  The key.
     *
     * @throws \RuntimeException When OpenSSL cannot sign.
     */
    private function signed(array $notice, self $signer): string
    {
        $text = (new MessageValidator)->getStringToSign(new Message([...$notice, 'Signature' => 'unsigned']));
        if (! openssl_sign($text, $signature, $signer->key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('OpenSSL could not sign a test notice.');
        }

        return (string) json_encode([...$notice, 'Signature' => base64_encode($signature)], JSON_UNESCAPED_SLASHES);
    }
}
