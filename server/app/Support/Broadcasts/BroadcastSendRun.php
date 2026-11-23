<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

/**
 * What one run of the sends of broadcasts did (docs/design.md MSG-4): how many sends it started, how many
 * recipients it reached, and how many sends it finished.
 */
final readonly class BroadcastSendRun
{
    /**
     * @param  int  $started  The sends started.
     * @param  int  $reached  The recipients whose message was recorded and queued.
     * @param  int  $finished  The sends finished.
     */
    public function __construct(
        public int $started,
        public int $reached,
        public int $finished,
    ) {}
}
