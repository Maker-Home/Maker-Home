<?php

declare(strict_types=1);

namespace Plugins\SesEmail;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Aws\Exception\AwsException;
use Aws\Sns\Message as Notice;
use Illuminate\Mail\Message;
use Illuminate\Support\HtmlString;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;

/**
 * Email through Amazon SES (docs/design.md MSG-1, MSG-6, D157): the first message transport, and the
 * receiver of the bounces and complaints SES publishes to one SNS topic.
 *
 * Sending goes through Laravel's mailer over its SES transport, built at each call from the plugin's
 * own settings ({@see AmazonClients}), to one person's address, from the address in the settings and
 * with the configuration set they name. It carries email to a person and nothing else, and finds no
 * accounts. It keeps no answer of its own: the core records what each send answered, and never hands one
 * message over twice (R101); SES takes no idempotency key. An address that is not one is
 * `noWorkingChannel`, checked before the call, so the core tries the next channel. None of the errors SES
 * answers a send with is about the recipient alone: each, its rejections of a message among them, which
 * are the account's own (an identity not verified, an account still in SES's sandbox), and settings that
 * are not complete, are `unavailable`, so the message waits and the fault is seen; SES that cannot be
 * reached in time is a time-out fault.
 *
 * A notice is proven at the door ({@see NoticeProof}). A bounce or a complaint is proven and named by
 * the message it is about, with Amazon's own id for the notice, so the door knows the notice when Amazon
 * sends it again; processing hands each report to the core's {@see DeliveryReports}, which
 * takes a report twice with no further effect. A subscription confirmation is proven by asking Amazon
 * back, through SNS with the plugin's own key: confirming it with the token it carries succeeds only
 * for a token Amazon issued for the topic. Neither a message's body nor a notice's is ever logged, and
 * no refusal or fault carries a secret or anything SES said in words of its own.
 */
final readonly class SesEmailTransport implements MessageTransportInterface, WebhookReceiver
{
    /**
     * @param  PluginContext  $context  Its settings and its own store.
     * @param  AmazonClients  $clients  Amazon's clients, from the settings.
     * @param  NoticeProof  $proof  Proves a notice.
     * @param  DeliveryReports  $reports  Takes the bounces and complaints.
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginContext $context,
        private AmazonClients $clients,
        private NoticeProof $proof,
        private DeliveryReports $reports,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask SES for the account the key belongs to, which proves the key and the region and changes
     * nothing, and say whether the account sends and is out of SES's sandbox (MSG-10); then, once the
     * notice settings are set, fetch the signing certificate from the address set, so a mistyped or stale
     * address is found before a notice is refused for it.
     *
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` for a certificate address that
     *                                 may not be fetched.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        $settings = SesSettings::read($this->context->settings);
        $refused = $settings->sendingRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        try {
            $account = $this->clients->ses($settings)->getAccount()->toArray();
        } catch (AwsException $failed) {
            return new SelfTestOutcome(false, $failed->isConnectionError()
                ? 'Amazon SES could not be reached in the region set.'
                : 'Amazon SES refused the call ('.self::codeOf($failed).'). Check the key, its policy and the region.');
        }
        $sending = ($account['SendingEnabled'] ?? false) === true;
        $production = ($account['ProductionAccessEnabled'] ?? false) === true;
        $quota = is_array($account['SendQuota'] ?? null) ? $account['SendQuota'] : [];
        $detail = 'Amazon SES took the key. Sending is '.($sending ? 'on' : 'off').'. '
            .($production ? 'The account is out of the sandbox.' : 'The account is still in the sandbox, so it sends only to verified addresses.')
            .sprintf(' It may send %d messages a day and has sent %d in the last 24 hours.', (int) ($quota['Max24HourSend'] ?? 0), (int) ($quota['SentLast24Hours'] ?? 0));
        $notices = $settings->noticeRefusal();
        if ($notices !== null) {
            return new SelfTestOutcome($sending, $detail.' Bounces and complaints cannot be heard yet: '.$notices);
        }
        $certificate = $this->proof->certificateRefusal($settings, $this->context);
        if ($certificate?->code === RefusalCode::AddressRefused) {
            return $certificate;
        }

        return $certificate === null
            ? new SelfTestOutcome($sending, $detail.' The signing certificate was fetched from the address set.')
            : new SelfTestOutcome(false, $detail.' The signing certificate could not be had from the address set, so no bounce or complaint can be proven: '.$certificate->message);
    }

    /**
     * Send one email to one person.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `noWorkingChannel` for another channel, a shared
     *                             place or an address that is not one; `unavailable` for settings that
     *                             are not complete or any refusal of SES's.
     *
     * @throws PluginTimedOut When SES cannot be reached in time.
     * @throws PluginFailure When the mailer fails before SES is called.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        $address = $message->to->address;
        if ($message->channel !== MessageChannel::Email || $address === null) {
            return self::noWorkingChannel('This transport carries email to one person.');
        }
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return self::noWorkingChannel('The recipient\'s address is not an email address.');
        }
        $settings = SesSettings::read($this->context->settings);
        $refused = $settings->sendingRefusal();
        if ($refused !== null) {
            return $refused;
        }
        try {
            $from = Address::create((string) $settings->fromAddress);
        } catch (\InvalidArgumentException) {
            return new Refusal(RefusalCode::Unavailable, 'The address messages come from is not an email address. Set it on the plugin\'s settings.', 'The plugin\'s settings are not complete.', ['fromAddress' => 'Not an email address.']);
        }
        $views = ['text' => new HtmlString($message->text)];
        if ($message->html !== null) {
            $views['html'] = new HtmlString($message->html);
        }
        try {
            $sent = $this->clients->mailer($settings)->send($views, static function (Message $mail) use ($message, $address, $from): void {
                $mail->from($from->getAddress(), $from->getName() === '' ? null : $from->getName())->to($address)->subject($message->subject ?? '');
                $mail->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
                if ($message->unsubscribeAddress !== null) {
                    // A mail application's one-click unsubscribe (RFC 8058), which SES passes on as written.
                    $mail->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$message->unsubscribeAddress.'>');
                    $mail->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                }
            });
        } catch (TransportExceptionInterface $failed) {
            return $this->refusalOf($failed);
        }
        $id = $sent?->getHeaders()->get('X-SES-Message-ID')?->getBodyAsString() ?? '';

        return new SentMessage($id, $this->clock->now());
    }

    /**
     * It finds no accounts: email is sent to the address itself, and it does not declare that it finds one.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        return null;
    }

    /**
     * Verify a notice by its signature, then name the message it is about; a subscription confirmation
     * is verified with its sender.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $notice = $this->proof->prove($call, SesSettings::read($this->context->settings), $this->context);
        if (! $notice instanceof Notice) {
            return $notice;
        }
        $recordKey = self::recordKeyOf($notice);

        return $notice['Type'] === 'SubscriptionConfirmation' ? WebhookVerification::verifyWithSender($recordKey, true) : WebhookVerification::verified($recordKey, null, self::senderIdOf($notice));
    }

    /**
     * What is kept of a call ({@see KeptNotice}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptNotice::of($call);
    }

    /**
     * Confirm a subscription to the topic in the settings, with the token the confirmation carries:
     * Amazon takes it only when it issued it for that topic.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookVerification|Refusal A refusal with code `unavailable` when Amazon cannot be asked now.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $notice = NoticeProof::read($call->body);
        if (is_string($notice) || $notice['Type'] !== 'SubscriptionConfirmation' || ! is_string($notice['Token'])) {
            return WebhookVerification::refused('Only a subscription confirmation is asked back.');
        }
        $settings = SesSettings::read($this->context->settings);
        $topic = $settings->topicArn;
        if ($topic === null || $notice['TopicArn'] !== $topic) {
            return WebhookVerification::refused('The confirmation is for a topic other than the one in the settings.');
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        try {
            $this->clients->sns($settings)->confirmSubscription([
                'TopicArn' => $topic,
                'Token' => $notice['Token'],
                'AuthenticateOnUnsubscribe' => 'true',
            ]);
        } catch (AwsException $failed) {
            if ($failed->isConnectionError() || ($failed->getStatusCode() ?? 500) >= 500) {
                return new Refusal(RefusalCode::Unavailable, 'Amazon\'s notification service could not be asked to confirm the subscription now.', 'The confirmation is held until it is replayed.');
            }

            return WebhookVerification::refused('Amazon did not confirm the subscription ('.self::codeOf($failed).').');
        }
        $this->log->info('Subscription to the notice topic confirmed', ['plugin' => $this->context->name]);

        return WebhookVerification::verified(self::recordKeyOf($notice), null, self::senderIdOf($notice) ?? 'confirmation:'.hash('sha256', $call->body));
    }

    /**
     * Hand each bounce and complaint a notice reports to the core.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal The core's refusal when it cannot take a report now.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $notice = NoticeProof::read($call->body);
        if (is_string($notice)) {
            return new WebhookResult('The call is not a notification, so nothing was done.');
        }
        if ($notice['Type'] === 'SubscriptionConfirmation') {
            return new WebhookResult('The subscription to the topic is confirmed.');
        }
        if ($notice['Type'] === 'UnsubscribeConfirmation') {
            $this->log->warning('The notice topic\'s subscription has ended', ['plugin' => $this->context->name]);

            return new WebhookResult('Amazon says the subscription to the topic has ended, so no bounce or complaint is heard until it is subscribed again.');
        }
        $delivery = DeliveryNotice::read(is_string($notice['Message']) ? $notice['Message'] : '');
        if ($delivery === null) {
            return new WebhookResult('The notification is not one of SES\'s about a message, so nothing was done.');
        }
        foreach ($delivery->reports as $report) {
            $taken = $this->reports->record($report);
            if ($taken instanceof Refusal) {
                return $taken;
            }
        }

        return new WebhookResult(sprintf('SES reported %s about one message, for %d address(es).', $delivery->type === DeliveryNotice::OTHER_TYPE ? $delivery->type : 'a '.$delivery->type, count($delivery->reports)));
    }

    /**
     * Amazon's own id for a notice, the same each time its notice service tries it again; null where it is
     * not of the form Amazon gives.
     *
     * @param  Notice  $notice  The notice, proven.
     */
    private static function senderIdOf(Notice $notice): ?string
    {
        $id = $notice['MessageId'];

        return is_string($id) && preg_match('/^[A-Za-z0-9-]{1,100}$/', $id) === 1 ? $id : null;
    }

    /**
     * The record a notice is about: the message an SES event names, else the notice itself.
     *
     * @param  Notice  $notice  The notice.
     */
    private static function recordKeyOf(Notice $notice): string
    {
        $delivery = $notice['Type'] === 'Notification' && is_string($notice['Message']) ? DeliveryNotice::read($notice['Message']) : null;
        $key = $delivery->messageId ?? (is_string($notice['MessageId']) ? $notice['MessageId'] : '');

        return mb_substr($key, 0, WebhookVerification::RECORD_KEY_MAX_LENGTH);
    }

    /**
     * The refusal of a send SES did not take.
     *
     * @param  TransportExceptionInterface  $failed  What the mailer threw.
     *
     * @throws PluginTimedOut When SES could not be reached in time.
     * @throws PluginFailure When the mailer failed before SES was called.
     */
    private function refusalOf(TransportExceptionInterface $failed): Refusal
    {
        $amazon = $failed->getPrevious();
        if (! $amazon instanceof AwsException) {
            throw new PluginFailure('Laravel\'s mailer failed before Amazon SES was called.');
        }
        if ($amazon->isConnectionError()) {
            throw new PluginTimedOut('Amazon SES could not be reached in time.');
        }
        $code = self::codeOf($amazon);

        return new Refusal(RefusalCode::Unavailable, "Amazon SES did not take the message ({$code}).", 'The outside system refused the call for a reason that is not about the recipient.');
    }

    /**
     * Amazon's own code for what it refused, which carries nothing of the call.
     *
     * @param  AwsException  $failed  Its refusal.
     */
    private static function codeOf(AwsException $failed): string
    {
        $code = $failed->getAwsErrorCode();

        return is_string($code) && preg_match('/^[A-Za-z0-9.]{1,100}$/', $code) === 1 ? $code : 'an error with no code';
    }

    /**
     * The refusal of a message this transport cannot carry.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function noWorkingChannel(string $why): Refusal
    {
        return new Refusal(RefusalCode::NoWorkingChannel, 'This email could not be delivered to that address.', $why);
    }
}
