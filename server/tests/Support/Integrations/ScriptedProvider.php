<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A provider whose behaviour a test scripts ({@see ProviderScript}): a message transport that receives
 * calls. A call is genuine when it carries, in `x-test-signature`, the HMAC-SHA-256 of its body under the
 * secret setting `signingSecret`. The body is JSON naming its record (`record`) and its own id (`id`), and
 * where it carries one the sender's id for it (`senderId`), which a proven call names; one
 * that says `"unsigned": true` and carries no signature is to be asked back, and asking back proves it
 * unless it says `"genuine": false`, naming it by its sender's id where it carries one; one that is signed and says `"askBack": true` is to be asked back,
 * its signature having verified. Processing keeps the call's id in the script and in its own store,
 * and what it was handed with the call. Told to, it answers a refusal of its own, with words that must not
 * reach a caller who proved nothing.
 */
final readonly class ScriptedProvider implements MessageTransport, WebhookReceiver
{
    /** The header of the signature. */
    public const string SIGNATURE = 'x-test-signature';

    /**
     * @param  ProviderContext  $context  Its name, settings and store.
     * @param  ProviderScript  $script  What the test says it does.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ProviderContext $context,
        private ProviderScript $script,
        private ClockInterface $clock,
    ) {}

    /**
     * The signature of a body under a secret, as its outside system sends it.
     *
     * @param  string  $body  The body.
     * @param  string  $secret  The secret.
     */
    public static function signature(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /**
     * Pass once the signing secret is set.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        if ($this->script->before($this->context->name, 'selfTest')) {
            return new SelfTestOutcome(true, str_repeat('x', SelfTestOutcome::DETAIL_MAX_LENGTH + 1));
        }

        return $this->context->settings->text('signingSecret') === null
            ? new SelfTestOutcome(false, 'No signing secret is set.')
            : new SelfTestOutcome(true, 'The signing secret is set.');
    }

    /**
     * Take a message.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage
    {
        if ($this->script->writesThenThrows($this->context->name, 'send')) {
            $this->context->store->put('half-sent', $message->idempotencyKey);

            throw new \RuntimeException('The scripted provider was told to throw after it wrote.');
        }
        $this->script->before($this->context->name, 'send');

        return new SentMessage('scripted-'.$message->idempotencyKey, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
    }

    /**
     * Prove a call by its signature, or ask back for an unsigned one.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        $this->script->before($this->context->name, 'prove');
        if ($this->script->refuses($this->context->name, 'prove')) {
            return new Refusal(RefusalCode::Unavailable, 'Scripted provider internals are down.', 'The scripted provider was told to refuse at its door.');
        }
        $data = json_decode($call->body, true);
        $record = is_array($data) && is_string($data['record'] ?? null) ? $data['record'] : null;
        $signature = $call->header(self::SIGNATURE);
        if ($signature === null && is_array($data) && ($data['unsigned'] ?? false) === true && $record !== null) {
            return CallProof::askBack($record);
        }
        $secret = $this->context->settings->text('signingSecret');
        if ($signature === null || $secret === null || ! hash_equals(self::signature($call->body, $secret), $signature)) {
            return CallProof::refused('The signature is not valid.');
        }

        if (is_array($data) && ($data['askBack'] ?? false) === true && $record !== null) {
            return CallProof::askBack($record, true);
        }
        $answer = is_array($data) && is_string($data['answer'] ?? null) ? $data['answer'] : null;
        $senderCallId = is_array($data) && is_string($data['senderId'] ?? null) ? $data['senderId'] : null;

        return $record === null ? CallProof::refused('The call names no record.') : CallProof::proven($record, $answer, $senderCallId);
    }

    /**
     * Prove a call by asking back: genuine unless it says otherwise.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        $this->script->before($this->context->name, 'askBack');
        $data = json_decode($call->body, true);
        if (! is_array($data) || ! is_string($data['record'] ?? null) || ($data['genuine'] ?? true) === false) {
            return CallProof::refused('The sender did not confirm it.');
        }

        return CallProof::proven($data['record'], null, is_string($data['senderId'] ?? null) ? $data['senderId'] : null);
    }

    /**
     * Keep the call's id, or fail as the script says.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall|Refusal
    {
        $this->script->before($this->context->name, 'process');
        $data = json_decode($call->body, true);
        $id = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : '';
        if ($this->script->failsProcessing($this->context->name, $id)) {
            return new Refusal(RefusalCode::Unavailable, 'The outside system is down.', 'The scripted provider was told to fail this call.');
        }
        $this->context->store->put('lastProcessed', $id);
        $this->script->processed[$this->context->name][] = $id;
        $this->script->handed[$this->context->name][] = ['idempotencyKey' => $call->idempotencyKey, 'headers' => $call->headers];

        return new ProcessedCall('Kept the call.');
    }

    /**
     * It finds no account: it does not declare that it finds one.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        return null;
    }
}
