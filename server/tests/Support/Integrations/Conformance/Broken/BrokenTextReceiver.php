<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\TextReplyCases;

/**
 * A text transport's receiver of replies, broken on purpose in one way, so a test can show the cases of
 * {@see TextReplyCases} failing it (docs/design.md MSG-9, LOG-3).
 * With no flaw it keeps every rule: a reply's body is JSON naming the number it came from (`from`), the
 * words (`words`) and its own id (`id`); every reply is proven at the door; a reply that is the one word
 * STOP or HELP, in any case, is kept as its number and which of the two, and handed to the core as that;
 * any other is kept as its id alone and handed nothing; and the core's refusal is answered as it is.
 */
final class BrokenTextReceiver implements WebhookReceiver
{
    /** How many stops it has worked. */
    private int $stopsWorked = 0;

    /**
     * @param  TextReplies  $replies  The core's taker of replies.
     * @param  ?BrokenTextReplyFlaw  $flaw  How it is broken; null for not at all.
     */
    public function __construct(
        private readonly TextReplies $replies,
        private readonly ?BrokenTextReplyFlaw $flaw = null,
    ) {}

    /**
     * Verify every reply, named by its id.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification
    {
        $data = self::data($call->body);

        return WebhookVerification::verified($data['from'] ?? 'unknown', null, $data['id'] ?? null);
    }

    /**
     * Keep a stop or a request for help as its number and which, and any other reply as its id alone.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        if ($this->flaw === BrokenTextReplyFlaw::KeepsTheWords) {
            return $call->body;
        }
        $data = self::data($call->body);
        $reply = $this->replyOf($data['words'] ?? '');

        return (string) json_encode($reply === null ? ['id' => $data['id'] ?? null] : ['id' => $data['id'] ?? null, 'from' => $data['from'] ?? null, 'reply' => $reply]);
    }

    /**
     * Nothing is verified with its sender.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification
    {
        return WebhookVerification::refused('Every reply is proven at the door.');
    }

    /**
     * Hand a stop or a request for help to the core.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $data = self::data($call->body);
        $reply = $data['reply'] ?? $this->replyOf($data['words'] ?? '');
        $from = $data['from'] ?? null;
        if ($reply === null || $from === null || ($reply === 'stop' && $this->flaw === BrokenTextReplyFlaw::TellsNoStop)) {
            return new WebhookResult('Nothing to do.');
        }
        if ($reply === 'stop' && $this->flaw !== BrokenTextReplyFlaw::StopIsHelp) {
            $this->stopsWorked++;
            $taken = $this->replies->stop($this->flaw === BrokenTextReplyFlaw::ChangesTheNumber && $this->stopsWorked > 1 ? ltrim($from, '+') : $from);
        } else {
            $taken = $this->replies->help($from);
        }
        if ($taken instanceof Refusal && $this->flaw !== BrokenTextReplyFlaw::IgnoresTheRefusal) {
            return $taken;
        }

        return new WebhookResult('A reply was taken.');
    }

    /**
     * What a reply's words are: stop, help, or null for anything else.
     *
     * @param  string  $words  The words.
     */
    private function replyOf(string $words): ?string
    {
        $word = strtoupper(trim($words));
        if ($this->flaw === BrokenTextReplyFlaw::ReadsAnyStop && str_contains($word, 'STOP')) {
            return 'stop';
        }

        return match ($word) {
            'STOP' => 'stop',
            'HELP' => 'help',
            default => null,
        };
    }

    /**
     * The text fields of a body of JSON.
     *
     * @param  string  $body  The body.
     * @return array<string, string>
     */
    private static function data(string $body): array
    {
        $data = json_decode($body, true);

        return is_array($data) ? array_filter($data, static fn (mixed $value, int|string $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH) : [];
    }
}
