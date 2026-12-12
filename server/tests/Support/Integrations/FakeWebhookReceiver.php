<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\IncomingWebhooks\KeptFields;
use App\Support\Refusal;

/**
 * A working webhook receiver in memory (docs/design.md INT-5, SEC-26): a call is genuine when it carries
 * the HMAC-SHA-256 of its timestamp and body under the receiver's secret, made within five minutes of its
 * arrival. The body is JSON naming its record (`record`) and its own id (`id`). A call that carries no
 * signature is to be asked back, and asking back asks its sender at {@see SENDER_HOST}, the one address
 * its settings would fix, and proves it, named by its id, unless it says `"genuine": false`. Processing
 * keeps each call's id once, so a call processed twice has no further effect. A proven call that carries
 * `answer` is to be answered with it, as plain text, as a chat product's check of an address is. Of a
 * call it keeps the fields it reads ({@see KEPT}), so a field of any other name never reaches the store.
 * Told that its sender fails the next asking back ({@see $senderFails}), it answers that it cannot tell
 * now, and proves nothing and refuses nothing.
 */
final class FakeWebhookReceiver implements WebhookReceiver
{
    /** The header of the signature. */
    public const string SIGNATURE = 'x-fake-signature';

    /** The header of the time it was signed, in seconds since the epoch. */
    public const string TIMESTAMP = 'x-fake-timestamp';

    /** The fields of a call it keeps: those it reads. */
    public const array KEPT = ['record', 'id', 'genuine', 'answer'];

    /** The host its sender is asked at, as its settings would fix it. */
    public const string SENDER_HOST = 'sender.example.test';

    /** How far from its arrival a signature may have been made, in seconds. */
    private const int TOLERANCE_SECONDS = 300;

    /** @var list<string> The ids of the calls it processed, in order, each once. */
    public array $processed = [];

    /** @var list<string> The host of each request it made of its sender, in order. */
    public array $askedOf = [];

    /** How its sender fails the next asking back: true unreachable, false answering 503; null for not at all. */
    public ?bool $senderFails = null;

    /**
     * @param  string  $secret  The signing secret it shares with its outside system.
     */
    public function __construct(#[\SensitiveParameter] private readonly string $secret) {}

    /**
     * The headers that sign a body at a moment, as the outside system sends them.
     *
     * @param  string  $secret  The signing secret.
     * @param  string  $body  The body.
     * @param  int  $timestamp  When it is signed, in seconds since the epoch.
     * @return array<string, string>
     */
    public static function signatureHeaders(#[\SensitiveParameter] string $secret, string $body, int $timestamp): array
    {
        return [self::SIGNATURE => hash_hmac('sha256', $timestamp.'.'.$body, $secret), self::TIMESTAMP => (string) $timestamp];
    }

    /**
     * Verify a call by its signature, or verify with the sender for one with none.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification
    {
        $record = self::field($call, 'record');
        $signature = $call->header(self::SIGNATURE);
        $timestamp = $call->header(self::TIMESTAMP);
        if ($signature === null && $timestamp === null && $record !== null) {
            return WebhookVerification::verifyWithSender($record);
        }
        if ($signature === null || $timestamp === null || preg_match('/^\d+$/', $timestamp) !== 1
            || abs($call->receivedAt->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$call->body, $this->secret), $signature)) {
            return WebhookVerification::refused('The signature or its timestamp is not valid.');
        }

        $answer = self::field($call, 'answer');

        return $record === null ? WebhookVerification::refused('The call names no record.') : WebhookVerification::verified($record, $answer);
    }

    /**
     * Keep the fields it reads.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptFields::ofJson($call->body, self::KEPT);
    }

    /**
     * Verify a call by asking its sender: genuine, and named by its id, unless it says otherwise; a
     * refusal with code `unavailable` while its sender fails.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $record = self::field($call, 'record');
        $id = self::field($call, 'id');
        $this->askedOf[] = self::SENDER_HOST;
        if ($this->senderFails !== null) {
            $unreachable = $this->senderFails;
            $this->senderFails = null;

            return new Refusal(RefusalCode::Unavailable, 'The sender cannot be asked now.', $unreachable ? 'The sender could not be reached.' : 'The sender answered 503.');
        }
        $data = json_decode($call->body, true);
        if ($record === null || $id === null || (is_array($data) && ($data['genuine'] ?? true) === false)) {
            return WebhookVerification::refused('The sender did not confirm the call.');
        }

        return WebhookVerification::verified($record, null, $id);
    }

    /**
     * Keep the call's id, once.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult
    {
        $id = self::field($call, 'id') ?? '';
        if (! in_array($id, $this->processed, true)) {
            $this->processed[] = $id;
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
