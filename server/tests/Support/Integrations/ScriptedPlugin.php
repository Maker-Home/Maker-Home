<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A plugin whose behaviour a test scripts ({@see PluginScript}): a message transport that receives
 * calls. A call is genuine when it carries, in `x-test-signature`, the HMAC-SHA-256 of its body under the
 * secret setting `signingSecret`. The body is JSON naming its record (`record`) and its own id (`id`), and
 * where it carries one the sender's id for it (`senderId`), which a proven call names; one
 * that says `"unsigned": true` and carries no signature is to be asked back, and asking back proves it
 * unless it says `"genuine": false`, naming it by its sender's id where it carries one, else by its `id`; one that is signed and says `"askBack": true` is to be asked back,
 * its signature having verified. A proven call that carries `answer` is answered with it, as XML where
 * it says `"answerAsXml": true` and as plain text otherwise. Processing keeps the call's id in the script and in its own store,
 * and what it was handed with the call. Told to, it answers a refusal of its own, with words that must not
 * reach a caller who proved nothing. Where its manifest declares that it says something of itself, it says
 * whether its signing secret is set, and told to answer nonsense it names the secret itself. It lists no
 * place a post may go to.
 */
final readonly class ScriptedPlugin implements MessageDestinations, MessageTransportInterface, PluginStatus, WebhookReceiver
{
    /** The header of the signature. */
    public const string SIGNATURE = 'x-test-signature';

    /**
     * @param  PluginContext  $context  Its name, settings and store.
     * @param  PluginScript  $script  What the test says it does.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PluginContext $context,
        private PluginScript $script,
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
    public function selfTest(): SelfTestResult
    {
        if ($this->script->before($this->context->name, 'selfTest')) {
            return new SelfTestResult(true, str_repeat('x', SelfTestResult::DETAIL_MAX_LENGTH + 1));
        }

        return $this->context->settings->text('signingSecret') === null
            ? new SelfTestResult(false, 'No signing secret is set.')
            : new SelfTestResult(true, 'The signing secret is set.');
    }

    /**
     * Whether the signing secret is set; told to answer nonsense, the secret itself.
     *
     * @return list<PluginDetail>
     */
    #[\Override]
    public function details(): array
    {
        $secret = $this->context->settings->text('signingSecret');
        if ($this->script->before($this->context->name, 'details')) {
            return [new PluginDetail('Signing secret', 'It is '.($secret ?? 'not set'))];
        }

        return [new PluginDetail('Signing secret', $secret === null ? 'Not set' : 'Set')];
    }

    /**
     * The problems the script gives it; told to answer nonsense, one that names its signing secret.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        if ($this->script->before($this->context->name, 'problems')) {
            return [new PluginProblem('Calls can\'t be proven', 'The signing secret is '.($this->context->settings->text('signingSecret') ?? 'not set').'.')];
        }

        return array_map(static fn (array $problem): PluginProblem => new PluginProblem($problem[0], $problem[1]), $this->script->problems[$this->context->name] ?? []);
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

            throw new \RuntimeException('The scripted plugin was told to throw after it wrote.');
        }
        $this->script->before($this->context->name, 'send');

        return new SentMessage('scripted-'.$message->idempotencyKey, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
    }

    /**
     * Verify a call by its signature, or verify with the sender for an unsigned one.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $this->script->before($this->context->name, 'prove');
        if ($this->script->refuses($this->context->name, 'prove')) {
            return new Refusal(RefusalCode::Unavailable, 'Scripted plugin internals are down.', 'The scripted plugin was told to refuse at its door.');
        }
        $data = json_decode($call->body, true);
        $record = is_array($data) && is_string($data['record'] ?? null) ? $data['record'] : null;
        $signature = $call->header(self::SIGNATURE);
        if ($signature === null && is_array($data) && ($data['unsigned'] ?? false) === true && $record !== null) {
            return WebhookVerification::verifyWithSender($record);
        }
        $secret = $this->context->settings->text('signingSecret');
        if ($signature === null || $secret === null || ! hash_equals(self::signature($call->body, $secret), $signature)) {
            return WebhookVerification::refused('The signature is not valid.');
        }

        if (is_array($data) && ($data['askBack'] ?? false) === true && $record !== null) {
            return WebhookVerification::verifyWithSender($record, true);
        }
        $answer = is_array($data) && is_string($data['answer'] ?? null) ? $data['answer'] : null;
        $sessionId = is_array($data) && is_string($data['senderId'] ?? null) ? $data['senderId'] : null;
        $answerType = is_array($data) && ($data['answerAsXml'] ?? false) === true ? WebhookResponse::XML_TYPE : WebhookResponse::CONTENT_TYPE;

        return $record === null ? WebhookVerification::refused('The call names no record.') : WebhookVerification::verified($record, $answer, $sessionId, $answerType);
    }

    /**
     * Keep the call's body without its field `notKept`, or behave as the script says.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string|Refusal
    {
        $this->script->before($this->context->name, 'keep');
        if ($this->script->refuses($this->context->name, 'keep')) {
            return new Refusal(RefusalCode::Unavailable, 'Scripted plugin internals are down.', 'The scripted plugin was told to refuse to say what is kept.');
        }
        $data = json_decode($call->body, true);
        if (! is_array($data) || ! array_key_exists('notKept', $data)) {
            return $call->body;
        }
        unset($data['notKept']);

        return (string) json_encode($data);
    }

    /**
     * Verify a call by asking the sender: genuine unless it says otherwise.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification
    {
        $this->script->before($this->context->name, 'askBack');
        $data = json_decode($call->body, true);
        if (! is_array($data) || ! is_string($data['record'] ?? null) || ($data['genuine'] ?? true) === false) {
            return WebhookVerification::refused('The sender did not confirm it.');
        }

        $sessionId = $data['senderId'] ?? $data['id'] ?? null;

        return WebhookVerification::verified($data['record'], null, is_string($sessionId) && $sessionId !== '' ? $sessionId : null);
    }

    /**
     * Keep the call's id, or fail as the script says.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $this->script->before($this->context->name, 'process');
        $data = json_decode($call->body, true);
        $id = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : '';
        if ($this->script->failsProcessing($this->context->name, $id)) {
            return new Refusal(RefusalCode::Unavailable, 'The outside system is down.', 'The scripted plugin was told to fail this call.');
        }
        $this->context->store->put('lastProcessed', $id);
        $this->script->processed[$this->context->name][] = $id;
        $this->script->handed[$this->context->name][] = ['idempotencyKey' => $call->idempotencyKey, 'headers' => $call->headers];

        return new WebhookResult('Kept the call.');
    }

    /**
     * It finds no account: it does not declare that it finds one.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        return null;
    }

    /**
     * It lists no place a post may go to.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList
    {
        return new MessageDestinationList([]);
    }
}
