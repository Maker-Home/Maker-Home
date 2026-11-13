<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Aws\Sns\Exception\InvalidSnsMessageException;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;

/**
 * Proves a notice Amazon's notice service posted (docs/design.md SEC-26), as Amazon documents it: the
 * notice is one of its three types, from the topic in the settings, signed within the window around its
 * arrival, and its signature (version 1 or 2) verifies under the certificate at the address in the
 * settings. The signature is checked by Amazon's own validator, which is given the certificate this
 * provider fetched itself ({@see SigningCertificates}), so the address a notice names is compared and
 * never fetched.
 *
 * A notice that fails any of these is refused with a reason that carries nothing of it. When the
 * settings are not complete, or the certificate cannot be had now, nothing can be told and the answer is
 * a refusal with code `unavailable`, so Amazon sends the notice again later.
 */
final readonly class NoticeProof
{
    /** The types of notice Amazon's notice service posts. */
    public const array TYPES = ['Notification', 'SubscriptionConfirmation', 'UnsubscribeConfirmation'];

    /** How long after it was signed a notice is still taken, in seconds: Amazon tries a notice again for up to an hour. */
    public const int MAXIMUM_AGE_SECONDS = 3600;

    /** How far ahead of its arrival a notice may say it was signed, in seconds, for clocks that differ. */
    public const int MAXIMUM_AHEAD_SECONDS = 300;

    /**
     * @param  SigningCertificates  $certificates  Fetches the certificate in the settings.
     */
    public function __construct(private SigningCertificates $certificates) {}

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
            return 'The body is not a notice of Amazon\'s notice service.';
        }

        return in_array($message['Type'], self::TYPES, true) ? $message : 'The notice is of a type Amazon\'s notice service does not post.';
    }

    /**
     * Prove a notice as it arrived.
     *
     * @param  IncomingCall  $call  The call.
     * @param  SesSettings  $settings  The topic and the certificate's address.
     * @return Message|CallProof|Refusal The proven notice; a refused proof saying why; a refusal with
     *                                   code `unavailable` when it cannot be told now.
     */
    public function prove(IncomingCall $call, SesSettings $settings): Message|CallProof|Refusal
    {
        $missing = $settings->noticeRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The provider cannot prove a notice until its settings are complete.');
        }
        $message = self::read($call->body);
        if (is_string($message)) {
            return CallProof::refused($message);
        }
        if ($message['TopicArn'] !== $settings->topicArn) {
            return CallProof::refused('The notice is from a topic other than the one in the settings.');
        }
        $signedAt = self::signedAt($message);
        if ($signedAt === null) {
            return CallProof::refused('The notice does not say when it was signed.');
        }
        $age = $call->receivedAt->getTimestamp() - $signedAt->getTimestamp();
        if ($age > self::MAXIMUM_AGE_SECONDS || $age < -self::MAXIMUM_AHEAD_SECONDS) {
            return CallProof::refused('The notice was not signed recently.');
        }
        if ($message['SigningCertURL'] !== $settings->signingCertificateAddress) {
            return CallProof::refused('The notice is signed with a certificate other than the one in the settings.');
        }
        $certificate = $this->certificates->fetch((string) $settings->signingCertificateAddress);
        if ($certificate instanceof Refusal) {
            return new Refusal(RefusalCode::Unavailable, $certificate->message, 'The signing certificate could not be had, so the notice cannot be proven now.');
        }
        try {
            (new MessageValidator(static fn (string $address): string => $certificate))->validate($message);
        } catch (InvalidSnsMessageException) {
            return CallProof::refused('The notice\'s signature does not verify under the certificate in the settings.');
        }

        return $message;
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
