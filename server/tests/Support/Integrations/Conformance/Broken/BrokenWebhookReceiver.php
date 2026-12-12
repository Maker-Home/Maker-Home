<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A receiver whose sender signs nothing, broken on purpose in one way, so a test can show the webhook
 * receiver's conformance suite failing it (docs/design.md SEC-26, PAY-54, R204, R205). With no flaw it
 * keeps every rule: the door answers ask back for every call and asks nobody; asking back asks the sender
 * once, at {@see SENDER_HOST}, which confirms a call it sent byte for byte, named by its id; a call
 * whose `x-broken-signature` header is the HMAC-SHA-256 of its body under {@see SECRET} is to be asked
 * back as one whose signature verified; and processing has its effect once for each idempotency key it is
 * handed. While its sender fails ({@see $senderFails}) asking back proves and refuses nothing: it throws
 * for a sender out of reach and answers `unavailable` for one that answers 503. The body is JSON naming
 * its record (`record`), its own id (`id`) and when its event was made (`at`, in seconds since the epoch),
 * which asking back has no rule about.
 *
 * Made to prove at the door, it stands for a receiver whose sender signs every call with that signature
 * and signs no time into it: a call whose signature verifies is proven there, whenever it arrives, and
 * named by its id; any other is refused; nothing is asked back.
 */
final class BrokenWebhookReceiver implements WebhookReceiver
{
    /** The host its sender is asked at, as its settings would fix it. */
    public const string SENDER_HOST = 'sender.example.test';

    /** The secret a signed call is signed with. */
    public const string SECRET = 'broken-receiver-secret';

    /** The header that carries a signature. */
    public const string SIGNATURE = 'x-broken-signature';

    /** @var list<string> The host of each request made of a sender, in order. */
    public array $asked = [];

    /** @var list<string> One entry for each time processing had its effect. */
    public array $effects = [];

    /** How its sender fails the next asking back: true unreachable, false answering 503; null for not at all. */
    public ?bool $senderFails = null;

    /** @var array<string, string> The calls its sender sent, by their id. */
    private array $sent = [];

    /** @var list<string> The idempotency keys processing has had its effect for. */
    private array $processedKeys = [];

    /**
     * @param  ?BrokenReceiverFlaw  $flaw  How it is broken; null for not at all.
     * @param  bool  $atTheDoor  Whether its sender signs every call and signs no time into it, so it
     *                           proves each at the door by its signature alone and names it by its id.
     */
    public function __construct(
        private readonly ?BrokenReceiverFlaw $flaw = null,
        private readonly bool $atTheDoor = false,
    ) {}

    /**
     * Note a call its sender sent, as the sender would confirm it.
     *
     * @param  string  $id  The call's id.
     * @param  string  $body  Its body.
     */
    public function sends(string $id, string $body): void
    {
        $this->sent[$id] = $body;
    }

    /**
     * Answer verify with the sender for every call, saying whether its signature verified.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification
    {
        if ($this->flaw === BrokenReceiverFlaw::AsksAtTheDoor) {
            $this->asked[] = self::SENDER_HOST;
        }
        $record = self::field($call, 'record');
        if ($record === null) {
            return WebhookVerification::refused('The call names no record.');
        }
        $signature = $call->header(self::SIGNATURE);
        $signed = $signature !== null && hash_equals(hash_hmac('sha256', $call->body, self::SECRET), $signature);
        if ($this->atTheDoor) {
            if (! $signed) {
                return WebhookVerification::refused('The call\'s signature does not verify.');
            }

            return WebhookVerification::verified($record, null, $this->flaw === BrokenReceiverFlaw::SignsNoTimeAndNamesNoCall ? null : self::field($call, 'id'));
        }

        return WebhookVerification::verifyWithSender($record, match ($this->flaw) {
            BrokenReceiverFlaw::SaysSigned => true,
            BrokenReceiverFlaw::SaysSignedForAnySignature => $signature !== null,
            BrokenReceiverFlaw::SaysUnsigned => false,
            default => $signed,
        });
    }

    /**
     * Keep the call whole: its sender confirms it byte for byte, and it carries nothing of a card.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return $call->body;
    }

    /**
     * Ask the sender whether it sent the call.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     *
     * @throws \RuntimeException When its sender is out of reach.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $record = self::field($call, 'record');
        $id = self::field($call, 'id');
        if ($this->flaw === BrokenReceiverFlaw::JudgesByBody) {
            return $record === null || $id === null ? WebhookVerification::refused('The call names no record.') : WebhookVerification::verified($record, null, $id);
        }
        $named = self::field($call, 'confirmAt');
        $this->asked[] = $this->flaw === BrokenReceiverFlaw::AsksTheCallsAddress && $named !== null ? (string) parse_url($named, PHP_URL_HOST) : self::SENDER_HOST;
        if ($this->flaw === BrokenReceiverFlaw::AsksTwice) {
            $this->asked[] = self::SENDER_HOST;
        }
        if ($this->senderFails !== null) {
            $unreachable = $this->senderFails;
            $this->senderFails = null;
            if ($this->flaw === BrokenReceiverFlaw::RefusesWhileTheSenderIsDown) {
                return WebhookVerification::refused('The sender did not answer.');
            }
            if ($unreachable) {
                throw new \RuntimeException('The sender could not be reached.');
            }

            return new Refusal(RefusalCode::Unavailable, 'The sender cannot be asked now.', 'The sender answered 503.');
        }
        if ($record === null || $id === null || ! isset($this->sent[$id]) || ! hash_equals($this->sent[$id], $call->body)) {
            return WebhookVerification::refused($this->flaw === BrokenReceiverFlaw::ReasonHoldsACard ? 'The sender did not confirm card 4111 1111 1111 1111.' : 'The sender did not confirm the call.');
        }
        $madeAt = self::field($call, 'at');
        if ($this->flaw === BrokenReceiverFlaw::AppliesAnAgeRule && $madeAt !== null && $call->receivedAt->getTimestamp() - (int) $madeAt > 300) {
            return WebhookVerification::refused('The event was made too long ago.');
        }

        return match ($this->flaw) {
            BrokenReceiverFlaw::NamesNoCall => WebhookVerification::verified($record),
            BrokenReceiverFlaw::NamesByArrival => WebhookVerification::verified($record, null, $id.'@'.$call->receivedAt->getTimestamp()),
            BrokenReceiverFlaw::SenderIdHoldsACard => WebhookVerification::verified($record, null, '4111 1111 1111 1111 '.$id),
            default => WebhookVerification::verified($record, null, $id),
        };
    }

    /**
     * Have its effect once for each idempotency key; with the flaw that forgets the key, every time.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult
    {
        $key = $call->idempotencyKey;
        if ($this->flaw === BrokenReceiverFlaw::ForgetsTheKey || $key === null || ! in_array($key, $this->processedKeys, true)) {
            $this->effects[] = self::field($call, 'id') ?? '';
            if ($key !== null) {
                $this->processedKeys[] = $key;
            }
        }

        return new WebhookResult('Kept the call.');
    }

    /**
     * A text field of the call's JSON body.
     *
     * @param  IncomingWebhook  $call  The call.
     * @param  string  $name  The field.
     */
    private static function field(IncomingWebhook $call, string $name): ?string
    {
        $data = json_decode($call->body, true);
        $value = is_array($data) ? ($data[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
