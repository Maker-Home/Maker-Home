<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\IncomingReply;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\ReplyTaken;
use App\Support\Refusal;

/**
 * The core's taker of replies for a transport's own tests (docs/design.md INT-5, EVT-46): it keeps every reply
 * it is handed, in order, and answers what the test sets, placed by default.
 */
final class RecordingMessageReplies implements MessageReplies
{
    /** @var list<IncomingReply> Every reply handed in, in order. */
    public array $taken = [];

    /** What it answers each reply. */
    public ReplyTaken|Refusal $answer;

    /**
     * Placed, until the test sets another answer.
     */
    public function __construct()
    {
        $this->answer = new ReplyTaken(true);
    }

    /**
     * Keep the reply, and answer what the test set.
     *
     * @param  IncomingReply  $reply  The reply.
     */
    #[\Override]
    public function take(IncomingReply $reply): ReplyTaken|Refusal
    {
        $this->taken[] = $reply;

        return $this->answer;
    }
}
