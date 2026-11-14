<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;

/**
 * A receiver whose sender signs nothing, broken on purpose in one way, so a test can show the webhook
 * receiver's conformance suite failing it (docs/design.md SEC-26, PAY-54, R204, R205). With no flaw it
 * keeps every rule: the door answers ask back for every call and asks nobody; asking back asks the sender
 * once, at {@see SENDER_HOST}, which confirms a call it sent byte for byte, named by its id; a call
 * whose `x-broken-signature` header is the HMAC-SHA-256 of its body under {@see SECRET} is to be asked
 * back as one whose signature verified; and processing has its effect once for each idempotency key it is
 * handed. The body is JSON naming its record (`record`) and its own id (`id`).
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

    /** @var array<string, string> The calls its sender sent, by their id. */
    private array $sent = [];

    /** @var list<string> The idempotency keys processing has had its effect for. */
    private array $processedKeys = [];

    /**
     * @param  ?BrokenReceiverFlaw  $flaw  How it is broken; null for not at all.
     */
    public function __construct(private readonly ?BrokenReceiverFlaw $flaw = null) {}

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
     * Answer ask back for every call, saying whether its signature verified.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof
    {
        if ($this->flaw === BrokenReceiverFlaw::AsksAtTheDoor) {
            $this->asked[] = self::SENDER_HOST;
        }
        $record = self::field($call, 'record');
        if ($record === null) {
            return CallProof::refused('The call names no record.');
        }
        $signature = $call->header(self::SIGNATURE);
        $signed = $signature !== null && hash_equals(hash_hmac('sha256', $call->body, self::SECRET), $signature);

        return CallProof::askBack($record, match ($this->flaw) {
            BrokenReceiverFlaw::SaysSigned => true,
            BrokenReceiverFlaw::SaysUnsigned => false,
            default => $signed,
        });
    }

    /**
     * Keep the call whole: its sender confirms it byte for byte, and it carries nothing of a card.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    #[\Override]
    public function keep(IncomingCall $call): string
    {
        return $call->body;
    }

    /**
     * Ask the sender whether it sent the call.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        $record = self::field($call, 'record');
        $id = self::field($call, 'id');
        if ($this->flaw === BrokenReceiverFlaw::JudgesByBody) {
            return $record === null || $id === null ? CallProof::refused('The call names no record.') : CallProof::proven($record, null, $id);
        }
        $named = self::field($call, 'confirmAt');
        $this->asked[] = $this->flaw === BrokenReceiverFlaw::AsksTheCallsAddress && $named !== null ? (string) parse_url($named, PHP_URL_HOST) : self::SENDER_HOST;
        if ($this->flaw === BrokenReceiverFlaw::AsksTwice) {
            $this->asked[] = self::SENDER_HOST;
        }
        if ($record === null || $id === null || ! isset($this->sent[$id]) || ! hash_equals($this->sent[$id], $call->body)) {
            return CallProof::refused('The sender did not confirm the call.');
        }

        return match ($this->flaw) {
            BrokenReceiverFlaw::NamesNoCall => CallProof::proven($record),
            BrokenReceiverFlaw::NamesByArrival => CallProof::proven($record, null, $id.'@'.$call->receivedAt->getTimestamp()),
            default => CallProof::proven($record, null, $id),
        };
    }

    /**
     * Have its effect once for each idempotency key; with the flaw that forgets the key, every time.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall
    {
        $key = $call->idempotencyKey;
        if ($this->flaw === BrokenReceiverFlaw::ForgetsTheKey || $key === null || ! in_array($key, $this->processedKeys, true)) {
            $this->effects[] = self::field($call, 'id') ?? '';
            if ($key !== null) {
                $this->processedKeys[] = $key;
            }
        }

        return new ProcessedCall('Kept the call.');
    }

    /**
     * A text field of the call's JSON body.
     *
     * @param  IncomingCall  $call  The call.
     * @param  string  $name  The field.
     */
    private static function field(IncomingCall $call, string $name): ?string
    {
        $data = json_decode($call->body, true);
        $value = is_array($data) ? ($data[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
