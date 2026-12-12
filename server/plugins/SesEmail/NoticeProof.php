<?php

declare(strict_types=1);

namespace Plugins\SesEmail;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Psr\Log\LoggerInterface;

/**
 * Proves a notice Amazon's notice service posted (docs/design.md SEC-26), as Amazon documents it: the
 * notice is one of its three types, from the topic in the settings, signed within the window around its
 * arrival, and its signature (version 1 or 2) verifies under the certificate at the address in the
 * settings. The signature is checked by Amazon's own validator, which is given the certificate this
 * plugin fetched itself ({@see SigningCertificates}), so the address a notice names is compared and
 * never fetched.
 *
 * A notice that fails any of these is refused with a reason that carries nothing of it; one whose
 * signature fields are not of the form Amazon gives is refused before anything is fetched. When the
 * settings are not complete, or the certificate cannot be had now, nothing can be told and the answer is
 * a refusal with code `unavailable`, so Amazon sends the notice again later.
 *
 * A notice from the topic in the settings that is signed with a certificate at another address of
 * Amazon's own form may mean that Amazon has changed its certificate and the setting is out of date
 * (R102). It is answered `unavailable`, so Amazon sends it again and it is not lost once the setting is
 * corrected, and an error that gives both addresses is logged, at most once in
 * {@see ALERT_EVERY_SECONDS} for the plugin whatever the address, so nobody can fill the faults with it.
 * That address is never fetched. A certificate address of any other form is refused.
 */
final readonly class NoticeProof
{
    /** The types of notice Amazon's notice service posts. */
    public const array TYPES = ['Notification', 'SubscriptionConfirmation', 'UnsubscribeConfirmation'];

    /** How long after it was signed a notice is still taken, in seconds: Amazon tries a notice again for up to an hour. */
    public const int MAXIMUM_AGE_SECONDS = 3600;

    /** How far ahead of its arrival a notice may say it was signed, in seconds, for clocks that differ. */
    public const int MAXIMUM_AHEAD_SECONDS = 300;

    /** How often the error about another certificate address is logged at most, in seconds. */
    public const int ALERT_EVERY_SECONDS = 3600;

    /** The key in the plugin's memory that marks the error as logged. */
    private const string ALERTED = 'otherSigningCertificateLogged';

    /**
     * @param  SigningCertificates  $certificates  Fetches the certificate in the settings.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private SigningCertificates $certificates,
        private LoggerInterface $log,
    ) {}

    /**
     * Read a notice's body, without proving it.
     *
     * @param  string  $body  The body as it arrived.
     * @return Message|string The notice; why it is not one, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): Message|string
    {
        try {
            $message = Message::fromJsonString($body);
        } catch (\InvalidArgumentException|\RuntimeException) {
            return 'The body is not a notification of Amazon\'s notification service.';
        }

        return in_array($message['Type'], self::TYPES, true) ? $message : 'The notification is of a type Amazon\'s notification service does not post.';
    }

    /**
     * Prove a notice as it arrived.
     *
     * @param  IncomingWebhook  $call  The call.
     * @param  SesSettings  $settings  The topic and the certificate's address.
     * @param  PluginContext  $context  The plugin's name and its memory, where the certificate is kept.
     * @return Message|WebhookVerification|Refusal The proven notice; a refused proof saying why; a refusal with
     *                                             code `unavailable` when it cannot be told now.
     */
    public function prove(IncomingWebhook $call, SesSettings $settings, PluginContext $context): Message|WebhookVerification|Refusal
    {
        $missing = $settings->noticeRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot prove a notice until its settings are complete.');
        }
        $message = self::read($call->body);
        if (is_string($message)) {
            return WebhookVerification::refused($message);
        }
        if ($message['TopicArn'] !== $settings->topicArn) {
            return WebhookVerification::refused('The notification is from a topic other than the one in the settings.');
        }
        $signedAt = self::signedAt($message);
        if ($signedAt === null) {
            return WebhookVerification::refused('The notification does not say when it was signed.');
        }
        $age = $call->receivedAt->getTimestamp() - $signedAt->getTimestamp();
        if ($age > self::MAXIMUM_AGE_SECONDS || $age < -self::MAXIMUM_AHEAD_SECONDS) {
            return WebhookVerification::refused('The notification was not signed recently.');
        }
        if (! is_string($message['Signature']) || ! in_array($message['SignatureVersion'], ['1', '2'], true)) {
            return WebhookVerification::refused('The notification\'s signature is not of the form Amazon gives.');
        }
        $address = (string) $settings->signingCertificateAddress;
        $named = $message['SigningCertURL'];
        if ($named !== $address) {
            if (is_string($named) && SigningCertificates::isAmazons($named)) {
                return $this->otherCertificate($context, $address, $named);
            }

            return WebhookVerification::refused('The notification is signed with a certificate other than the one in the settings.');
        }
        $certificate = $this->certificates->fetch($address, $context->cache);
        if ($certificate instanceof Refusal) {
            return self::notNow($certificate);
        }
        if (self::verifies($message, $certificate)) {
            return $message;
        }
        $fresh = $this->certificates->fetch($address, $context->cache, true);
        if ($fresh instanceof Refusal) {
            return self::notNow($fresh);
        }

        return $fresh !== $certificate && self::verifies($message, $fresh) ? $message : WebhookVerification::refused('The notification\'s signature does not verify under the certificate in the settings.');
    }

    /**
     * Whether a notice's signature verifies under a certificate, by Amazon's own validator. Anything the
     * validator cannot read is a signature that does not verify.
     *
     * @param  Message  $message  The notice.
     * @param  string  $certificate  The certificate, as PEM text.
     */
    private static function verifies(Message $message, string $certificate): bool
    {
        try {
            (new MessageValidator(static fn (string $address): string => $certificate))->validate($message);
        } catch (\Throwable) {
            // Amazon's validator throws its own exception for a signature that fails, and a type error or a
            // warning for fields it cannot read; each is a notice that is not proven.
            return false;
        }

        return true;
    }

    /**
     * The answer to a notice signed with a certificate at another address of Amazon's form: not now, and
     * an error for an admin, at most once in {@see ALERT_EVERY_SECONDS}.
     *
     * @param  PluginContext  $context  The plugin's name and its memory.
     * @param  string  $address  The certificate's address in the settings.
     * @param  string  $named  The address the notice names, checked to be of Amazon's form.
     */
    private function otherCertificate(PluginContext $context, string $address, string $named): Refusal
    {
        if ($context->cache->get(self::ALERTED) === null) {
            $context->cache->put(self::ALERTED, '1', self::ALERT_EVERY_SECONDS);
            $this->log->error('A notice from the topic is signed with a certificate at another address of Amazon\'s: the signing certificate\'s address in the settings may be out of date', ['plugin' => $context->name, 'settingAddress' => $address, 'noticeAddress' => $named]);
        }

        return new Refusal(RefusalCode::Unavailable, 'The notification is signed with a certificate at another of Amazon\'s addresses. Check the signing certificate\'s address in the settings.', 'The notice cannot be proven until the settings name the certificate it is signed with.');
    }

    /**
     * The answer when the certificate cannot be had now.
     *
     * @param  Refusal  $certificate  Why it could not.
     */
    private static function notNow(Refusal $certificate): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $certificate->message, 'The signing certificate could not be had, so the notice cannot be proven now.');
    }

    /**
     * Why no notice could be proven now with these settings, for the plugin's own test: the certificate
     * at the address in the settings, fetched now; null when it is had.
     *
     * @param  SesSettings  $settings  The settings, whose notice settings are complete.
     * @param  PluginContext  $context  The plugin's memory.
     * @return ?Refusal A refusal with code `addressRefused` for an address that may not be fetched, or
     *                  `unavailable` when it could not be fetched.
     */
    public function certificateRefusal(SesSettings $settings, PluginContext $context): ?Refusal
    {
        $certificate = $this->certificates->fetch((string) $settings->signingCertificateAddress, $context->cache, true);

        return $certificate instanceof Refusal ? $certificate : null;
    }

    /**
     * When a notice says it was signed; null when it does not say so readably.
     *
     * @param  Message  $message  The notice.
     */
    private static function signedAt(Message $message): ?\DateTimeImmutable
    {
        $timestamp = $message['Timestamp'];
        if (! is_string($timestamp) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/', $timestamp) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($timestamp);
        } catch (\Exception) {
            return null;
        }
    }
}
