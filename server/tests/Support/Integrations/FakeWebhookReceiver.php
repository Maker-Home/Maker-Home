<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\CallAnswer;
use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;

/**
 * A working webhook receiver in memory (docs/design.md INT-5, SEC-26): a call is genuine when it carries
 * the HMAC-SHA-256 of its timestamp and body under the receiver's secret, made within five minutes of its
 * arrival. The body is JSON naming its record (`record`) and its own id (`id`). A call that carries no
 * signature is to be asked back, and asking back proves it unless it says `"genuine": false`. Processing
 * keeps each call's id once, so a call processed twice has no further effect. A proven call that carries
 * `answer` is to be answered with it, as plain text, as a chat product's check of an address is.
 */
final class FakeWebhookReceiver implements WebhookReceiver
{
    /** The header of the signature. */
    public const string SIGNATURE = 'x-fake-signature';

    /** The header of the time it was signed, in seconds since the epoch. */
    public const string TIMESTAMP = 'x-fake-timestamp';

    /** How far from its arrival a signature may have been made, in seconds. */
    private const int TOLERANCE_SECONDS = 300;

    /** @var list<string> The ids of the calls it processed, in order, each once. */
    public array $processed = [];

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
     * Prove a call by its signature, or ask back for one with none.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof
    {
        $record = self::field($call, 'record');
        $signature = $call->header(self::SIGNATURE);
        $timestamp = $call->header(self::TIMESTAMP);
        if ($signature === null && $timestamp === null && $record !== null) {
            return CallProof::askBack($record);
        }
        if ($signature === null || $timestamp === null || preg_match('/^\d+$/', $timestamp) !== 1
            || abs($call->receivedAt->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$call->body, $this->secret), $signature)) {
            return CallProof::refused('The signature or its timestamp is not valid.');
        }

        $answer = self::field($call, 'answer');

        return $record === null ? CallProof::refused('The call names no record.') : CallProof::proven($record, $answer === null ? null : new CallAnswer($answer, 'text/plain; charset=utf-8'));
    }

    /**
     * Prove a call by asking back: genuine unless it says otherwise.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        $record = self::field($call, 'record');
        $data = json_decode($call->body, true);
        if ($record === null || (is_array($data) && ($data['genuine'] ?? true) === false)) {
            return CallProof::refused('The sender did not confirm the call.');
        }

        return CallProof::proven($record);
    }

    /**
     * Keep the call's id, once.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall
    {
        $id = self::field($call, 'id') ?? '';
        if (! in_array($id, $this->processed, true)) {
            $this->processed[] = $id;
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
