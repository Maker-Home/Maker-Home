<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\TextReplies;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * The {@see RecordingTransport} placed where a test's transport carries text (docs/design.md MSG-9): a
 * text to a number the test says opted out at the outside system is taken as a stop, through the core's
 * replies, from inside the send, and refused, as a text plugin does when its company says so. Only a
 * message transport that carries text is given the core's taker of replies, so this is the one placed
 * with that ability.
 */
final readonly class RecordingTextTransport extends RecordingTransport
{
    /** The core services its constructor takes, which every manifest that places it names. */
    public const array SERVICES = [ClockInterface::class, TextReplies::class];

    /**
     * @param  PluginContext  $context  Its name and its settings.
     * @param  TransportOutbox  $outbox  Where it keeps what it carried.
     * @param  ClockInterface  $clock  When it took a message.
     * @param  TextReplies  $replies  Takes the stop at a number that opted out.
     */
    public function __construct(
        PluginContext $context,
        TransportOutbox $outbox,
        ClockInterface $clock,
        private TextReplies $replies,
    ) {
        parent::__construct($context, $outbox, $clock);
    }

    /**
     * Take the stop at the number through the core, then refuse the text.
     *
     * @param  string  $to  The number.
     */
    #[\Override]
    protected function optedOut(string $to): Refusal
    {
        $stopped = $this->replies->stop($to);

        return $stopped instanceof Refusal ? $stopped : parent::optedOut($to);
    }
}
