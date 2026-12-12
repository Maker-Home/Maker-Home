<?php

declare(strict_types=1);

namespace Plugins\Twilio;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Texts through Twilio (docs/design.md MSG-1, MSG-6, MSG-9, D206): the first message transport that
 * carries texts, and the receiver of the calls Twilio posts back, a text's delivery state and an incoming
 * message. Every fact of Twilio's here is from Twilio's own pages; what only a real account can show is
 * listed in the comment of its sandbox test.
 *
 * A text is sent through one Messaging Service, never from a single number: sent with the service's id
 * and no sender, Twilio picks the sender from the service's pool. It goes to one number in its full form,
 * a plus and 7 to 15 digits, with the subject on a line of its own above the text, nothing escaped, since
 * a text has no markup, and at most 1,600 characters; any other channel, a shared place, another number
 * or a longer text is `channelUnsupported` before any call. The plugin's own address for calls is the
 * text's status callback, and the setting `validitySeconds` bounds how long Twilio may queue it. Twilio
 * takes no idempotency key, so none is passed: a run that dies after Twilio's answer can send one text
 * twice, as the contract says. A number Twilio refuses is `channelUnsupported`, and one that opted out at
 * Twilio is first taken as a stop, through the core's {@see TextReplies}. Too many calls at once, the key
 * refused, Twilio failing and any other refusal are `unavailable`, naming at most Twilio's code; Twilio out
 * of reach is a time-out fault.
 *
 * A call is proven at the door by its signature ({@see CallSignature}); no time is signed, so each is named
 * by Twilio's own id: a state by its message and its status, a message by its message. A failed state is a
 * bounce handed to the core's {@see DeliveryReports} ({@see DeliveryFaults}); a message that says stop or
 * asks for help is handed to {@see TextReplies}, and the words the core answers with are not sent, since
 * Twilio has replied already. What the plugin does with a stop, a dead number or who is texted is the
 * core's to decide. Of a call it keeps only what it processes ({@see KeptCall}), and a reply's words never.
 * Neither a text, a number, a call's body, Twilio's own words nor a secret reaches the log, a refusal, a
 * fault or a summary.
 */
final readonly class TwilioPlugin implements MessageTransportInterface, WebhookReceiver
{
    /** The most characters a text has, its subject included. */
    public const int MOST_CHARACTERS = 1_600;

    /** What a number a text goes to looks like: a plus and 7 to 15 digits, the first not a zero. */
    public const string NUMBER = '/^\+[1-9][0-9]{6,14}$/';

    /** What Twilio's id for a message it took looks like. */
    public const string MESSAGE_SID = '/^(SM|MM)[0-9a-fA-F]{32}$/';

    /** Twilio's code for too many calls at once, which it did not process and is safe to retry. */
    private const array OVER_LIMIT = ['20429'];

    /** Twilio's code for credentials refused. */
    private const array KEY_REFUSED = ['20003'];

    /** Twilio's codes that refuse the number or the text: not a valid number, not a mobile one, too long. */
    private const array REFUSES_RECIPIENT = ['21211', '21614', '21617'];

    /**
     * The answer to an incoming message: an empty TwiML document, which sends nothing back. Answered with
     * plain text, Twilio would text that text to the person.
     */
    public const string NO_REPLY = '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';

    /** How long an alert of the same type is held back after one is logged, in seconds. */
    private const int ALERT_SECONDS = 3_600;

    /**
     * @param  PluginContext  $context  Its settings, its store and its memory.
     * @param  TwilioApi  $api  Twilio's REST API.
     * @param  DeliveryReports  $reports  Takes the bounces.
     * @param  TextReplies  $replies  Takes the stops and the requests for help.
     * @param  ClockInterface  $clock  When a text is taken.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginContext $context,
        private TwilioApi $api,
        private DeliveryReports $reports,
        private TextReplies $replies,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Read the Messaging Service, which changes nothing, and say whether the key and the service work,
     * whether the service says its sender is registered with the carriers, whether its address for
     * incoming messages is the plugin's, and what of the settings is missing.
     *
     * @throws PluginTimedOut When Twilio cannot be reached in time.
     * @throws PluginFailure When Twilio's answer is larger than the plugin takes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = TwilioSettings::read($this->context->settings);
        $faults = $settings->sendingFaults();
        if (array_intersect_key($faults, array_flip(['accountSid', 'apiKeySid', 'apiKeySecret', 'messagingServiceSid'])) !== []) {
            return new SelfTestOutcome(false, 'Twilio cannot be called yet. '.implode(' ', $faults));
        }
        [$status, $service] = $this->api->readService((string) $settings->messagingServiceSid, (string) $settings->apiKeySid, (string) $settings->apiKeySecret);
        if ($status === 401) {
            return new SelfTestOutcome(false, 'Twilio refused the API key. Check the key\'s id and secret, and that the key may read the Messaging Service.');
        }
        if ($status === 404) {
            return new SelfTestOutcome(false, 'Twilio has no Messaging Service with the id set that this key can read.');
        }
        if ($status !== 200 || $service === null || ($service['sid'] ?? null) !== $settings->messagingServiceSid) {
            return new SelfTestOutcome(false, "Twilio answered the reading of the Messaging Service with status {$status}, which is not what its documentation gives.");
        }
        $detail = 'Twilio took the key and read the Messaging Service. '
            .(($service['us_app_to_person_registered'] ?? null) === true
                ? 'The service says its sender is registered with the carriers.'
                : 'The service does not say its sender is registered with the carriers, so texts to numbers in the United States are blocked until it is.')
            .(($service['inbound_request_url'] ?? null) === $settings->callAddress
                ? ' Its address for incoming messages is the plugin\'s.'
                : ' Its address for incoming messages is not the plugin\'s address, so replies of stop and help are not heard here.');
        $calls = $settings->callsRefusal();
        $detail .= ($faults === [] ? '' : ' '.implode(' ', $faults)).($calls === null ? '' : ' Twilio\'s calls cannot be proven yet: '.$calls);

        return new SelfTestOutcome($faults === [], $detail);
    }

    /**
     * Send one text, to one number.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `channelUnsupported` for another channel, a shared
     *                             place, a number not in its full form, a text too long, or a number or a
     *                             text Twilio refuses, one that opted out there among them; `unavailable`
     *                             for settings that are not complete, Twilio over its limit, refusing the
     *                             key, failing or refusing for any other reason; the core's refusal when
     *                             it cannot take the stop of a number that opted out at Twilio.
     *
     * @throws PluginTimedOut When Twilio cannot be reached in time.
     * @throws PluginFailure When Twilio's answer is larger than the plugin takes.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        $to = $message->to->address;
        if ($message->channel !== MessageChannel::Text || $to === null) {
            return self::channelUnsupported('This transport carries texts to one person.');
        }
        if (preg_match(self::NUMBER, $to) !== 1) {
            return self::channelUnsupported('The recipient\'s number is not in its full form, a plus and 7 to 15 digits.');
        }
        $subject = $message->subject === null ? '' : trim($message->subject);
        $body = ($subject === '' ? '' : $subject."\n").$message->text;
        if (mb_strlen($body) > self::MOST_CHARACTERS) {
            return self::channelUnsupported('The text is longer than the '.self::MOST_CHARACTERS.' characters Twilio takes.');
        }
        $settings = TwilioSettings::read($this->context->settings);
        $refused = $settings->sendingRefusal();
        if ($refused !== null) {
            return $refused;
        }
        [$status, $answer] = $this->api->createMessage((string) $settings->accountSid, [
            'To' => $to,
            'MessagingServiceSid' => (string) $settings->messagingServiceSid,
            'Body' => $body,
            'StatusCallback' => (string) $settings->callAddress,
            'ValidityPeriod' => (string) $settings->validitySeconds,
        ], (string) $settings->apiKeySid, (string) $settings->apiKeySecret);
        if ($status === 201) {
            $sid = $answer['sid'] ?? null;

            return is_string($sid) && preg_match(self::MESSAGE_SID, $sid) === 1
                ? new SentMessage($sid, $this->clock->now())
                : self::unavailable('Twilio\'s answer to the text is not what its documentation gives.');
        }

        return $this->refusalOf($status, $answer, $to);
    }

    /**
     * It finds no accounts: a text goes to the number itself.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        return null;
    }

    /**
     * Verify a call by its signature, then name the record it is about and Twilio's own id for it: for a
     * delivery state, its message, named with its status, answered with no body; for a message, the number
     * it came from, named by the message, answered with an empty TwiML document so that Twilio sends
     * nothing back. A call for another account is refused; a signed call of neither type is verified and
     * needs nothing done.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     * @return WebhookVerification|Refusal A refusal with code `unavailable` when the settings are not complete, or
     *                                     the call names a signing key that is not the one set.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $settings = TwilioSettings::read($this->context->settings);
        $missing = $settings->callsRefusal();
        if ($missing !== null) {
            return self::unavailable($missing, 'The plugin cannot prove a call until its settings are complete.');
        }
        $form = TwilioCall::read($call->body);
        $checked = CallSignature::check($call, $form, $settings);
        if (is_string($checked)) {
            $this->alert('otherSigningKey', 'A call from Twilio names a signing key that is not the one in the plugin\'s settings');

            return self::unavailable('A call from Twilio names a signing key that is not the one in the plugin\'s settings. Set the key\'s id and its secret.', 'The plugin cannot prove the call now.');
        }
        if ($checked instanceof WebhookVerification) {
            return $checked;
        }
        if ($form->field('AccountSid') !== $settings->accountSid) {
            return WebhookVerification::refused('The call is for an account other than the one in the settings.');
        }
        $id = $form->messageId();

        return match ($form->type()) {
            TwilioCall::STATE => $id === null || $form->status() === null
                ? WebhookVerification::verified('unreadableState')
                : WebhookVerification::verified($id, null, $id.':'.$form->status()),
            TwilioCall::MESSAGE => WebhookVerification::verified(self::numberKey($form->field('From')), self::NO_REPLY, $id, WebhookResponse::XML_TYPE),
            default => WebhookVerification::verified('otherCall'),
        };
    }

    /**
     * What is kept of a call ({@see KeptCall}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptCall::of(TwilioCall::read($call->body));
    }

    /**
     * Twilio signs every call, so none is verified with its sender.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification
    {
        return WebhookVerification::refused('Twilio signs every call, so none is asked back.');
    }

    /**
     * Hand what a verified call reports to the core: a failed delivery state as a bounce, a number that
     * opted out at Twilio as a stop as well, and a reply of stop or help as itself.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal The core's refusal when it cannot take a report or a reply now.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $form = TwilioCall::read($call->body);

        return match ($form->type()) {
            TwilioCall::STATE => $this->processState($form, $call->receivedAt),
            TwilioCall::MESSAGE => $this->processMessage($form),
            default => new WebhookResult('The call is neither a text\'s delivery state nor a message, so nothing was done.'),
        };
    }

    /**
     * Report a failed delivery state.
     *
     * @param  TwilioCall  $form  The state.
     * @param  \DateTimeImmutable  $arrived  When the call arrived, the report's moment: Twilio gives none.
     */
    private function processState(TwilioCall $form, \DateTimeImmutable $arrived): WebhookResult|Refusal
    {
        $status = $form->status();
        if ($status === null) {
            return new WebhookResult('The delivery state cannot be read, so nothing was done.');
        }
        $code = $form->errorCode();
        $fault = DeliveryFaults::of($status, $code);
        if ($fault === null) {
            return new WebhookResult("Twilio says a text is {$status}, which reports nothing.");
        }
        $to = trim((string) $form->field('To'));
        $id = $form->messageId();
        if ($fault->stops && $to !== '') {
            $stopped = $this->replies->stop($to);
            if ($stopped instanceof Refusal) {
                return $stopped;
            }
        }
        $withCode = $code === null ? '' : " with error {$code}";
        if ($to === '' || $id === null) {
            return new WebhookResult("Twilio says a text failed{$withCode} and names no number, so no report could be made.");
        }
        if ($fault->senderAtFault) {
            $this->alert('senderFault:'.$code, 'Twilio did not deliver a text for a fault of the sender\'s, not the number\'s', ['errorCode' => $code]);
        }
        $taken = $this->reports->record(new DeliveryReport($id, DeliveryReportType::Bounced, $to, $fault->permanent, $arrived));
        if ($taken instanceof Refusal) {
            return $taken;
        }

        return new WebhookResult("Twilio says a text failed{$withCode}, and a ".($fault->permanent ? 'lasting' : 'passing').' bounce was reported'.($fault->stops ? ' with a stop at the number.' : '.'));
    }

    /**
     * Hand a reply of stop or help to the core; any other message changes nothing.
     *
     * @param  TwilioCall  $form  The message.
     */
    private function processMessage(TwilioCall $form): WebhookResult|Refusal
    {
        $reply = $form->reply();
        if ($reply !== TwilioCall::STOP && $reply !== TwilioCall::HELP) {
            return new WebhookResult('A message that is neither stop nor help needs nothing done.');
        }
        $from = trim((string) $form->field('From'));
        if ($from === '') {
            return new WebhookResult("A reply of {$reply} names no number, so nothing was done.");
        }
        $taken = $reply === TwilioCall::STOP ? $this->replies->stop($from) : $this->replies->help($from);
        if ($taken instanceof Refusal) {
            return $taken;
        }

        return new WebhookResult("A reply of {$reply} was taken.");
    }

    /**
     * The refusal of a text Twilio did not take, by its status and its code; for a number that opted out
     * at Twilio, the stop is taken first.
     *
     * @param  int  $status  The answer's status.
     * @param  ?array<array-key, mixed>  $answer  Its body, where it is JSON.
     * @param  string  $to  The number.
     */
    private function refusalOf(int $status, ?array $answer, string $to): Refusal
    {
        $given = $answer['code'] ?? null;
        $code = (is_int($given) || is_string($given)) && preg_match('/^\d{1,10}$/', (string) $given) === 1 ? (string) $given : null;
        if ($status === 429 || in_array($code, self::OVER_LIMIT, true)) {
            return self::unavailable('Twilio has too many calls at once, and took nothing. The text is sent again later.');
        }
        if ($status === 401 || in_array($code, self::KEY_REFUSED, true)) {
            $this->log->error('Twilio refused the API key, so no text can be sent', ['plugin' => $this->context->name, 'status' => $status]);

            return self::unavailable('Twilio refused the API key. Check the key\'s id and secret on the plugin\'s settings.');
        }
        if (in_array($code, self::REFUSES_RECIPIENT, true)) {
            return self::channelUnsupported("Twilio refused the number or the text (error {$code}).");
        }
        if ($code === DeliveryFaults::OPTED_OUT) {
            $stopped = $this->replies->stop($to);

            return $stopped instanceof Refusal ? $stopped : self::channelUnsupported('The number opted out of texts at Twilio (error '.DeliveryFaults::OPTED_OUT.').');
        }

        return self::unavailable($code === null ? "Twilio did not take the text, and answered with status {$status}." : "Twilio did not take the text (error {$code}).");
    }

    /**
     * Log an error for an admin, at most once an hour for one type.
     *
     * @param  string  $type  The type, the key it is held back under.
     * @param  string  $message  The line, which carries nothing of a call.
     * @param  array<string, string|null>  $context  What else the line names: never a number or a text.
     */
    private function alert(string $type, string $message, array $context = []): void
    {
        if ($this->context->cache->claim('alert:'.$type, self::ALERT_SECONDS)) {
            $this->log->error($message, ['plugin' => $this->context->name, ...$context]);
        }
    }

    /**
     * The record a message is about: the number it came from, else a record of its own.
     *
     * @param  ?string  $from  The number, as Twilio sent it.
     */
    private static function numberKey(?string $from): string
    {
        $from = trim((string) $from);

        return $from !== '' && mb_strlen($from) <= WebhookVerification::RECORD_KEY_MAX_LENGTH && preg_match('/[\x00-\x1F\x7F]/', $from) === 0 ? $from : 'unreadableMessage';
    }

    /**
     * The refusal of a text Twilio cannot take now.
     *
     * @param  string  $why  Why, for an admin; nothing of Twilio's own words.
     * @param  string  $devMessage  For the developer.
     */
    private static function unavailable(string $why, string $devMessage = 'The message transport\'s outside system did not take the text.'): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, $devMessage);
    }

    /**
     * The refusal of a text this transport cannot carry.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function channelUnsupported(string $why): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'This text could not be delivered to that number.', $why);
    }
}
