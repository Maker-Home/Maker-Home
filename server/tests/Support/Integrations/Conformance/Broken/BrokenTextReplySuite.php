<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\TextReplyCases;
use Tests\Support\Integrations\RecordingTextReplies;

/**
 * The cases a text transport's receiver is held to for replies, run against {@see BrokenTextReceiver},
 * with one flaw or none, so a test can run each case and see it pass for the faithful receiver and fail
 * for a broken one. It is not a test of its own: nothing collects it, and the test that uses it names each
 * case it runs.
 */
final class BrokenTextReplySuite extends TestCase
{
    use TextReplyCases;

    /** The core's taker of replies of the case being run. */
    private ?RecordingTextReplies $replies = null;

    /** The receiver of the case being run. */
    private ?BrokenTextReceiver $current = null;

    /** How the receiver is broken; null for not at all. */
    private ?BrokenTextReplyFlaw $flaw = null;

    /**
     * The cases against a receiver broken in one way, or not at all.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  ?BrokenTextReplyFlaw  $flaw  The flaw.
     */
    public static function with(string $case, ?BrokenTextReplyFlaw $flaw): self
    {
        $suite = new self($case);
        $suite->flaw = $flaw;

        return $suite;
    }

    /**
     * The receiver, one for each case.
     */
    #[\Override]
    protected function textReceiver(): WebhookReceiver
    {
        return $this->current ??= new BrokenTextReceiver($this->textReplies(), $this->flaw);
    }

    /**
     * The core's taker of replies, one for each case.
     */
    #[\Override]
    protected function textReplies(): RecordingTextReplies
    {
        return $this->replies ??= new RecordingTextReplies;
    }

    /**
     * A reply, as JSON.
     *
     * @param  string  $from  The number.
     * @param  string  $words  The words.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function replyCall(string $from, string $words, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode(['from' => $from, 'words' => $words, 'id' => $callId]), 'application/json', [], $at);
    }
}
