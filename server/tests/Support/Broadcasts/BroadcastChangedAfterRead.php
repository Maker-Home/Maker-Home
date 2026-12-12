<?php

declare(strict_types=1);

namespace Tests\Support\Broadcasts;

use App\Contracts\PathRecordResolver;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Broadcasts\BroadcastChange;
use App\Support\Refusal;

/**
 * Resolves `broadcastId` as the broadcasts part does, then changes the broadcast through its book before the
 * permission step and the operation are reached: the order of two requests at once in which a change
 * commits just after the other request read the broadcast, made the same each time.
 */
final readonly class BroadcastChangedAfterRead implements PathRecordResolver
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  BroadcastChange  $change  The change made once the broadcast is read.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastChange $change,
    ) {}

    /**
     * The broadcast an id names, as it was read before the change.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     *
     * @throws \LogicException When the change is refused, which a draft's change never is.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Broadcast
    {
        $broadcast = $this->broadcasts->find($value);
        if ($broadcast === null) {
            return null;
        }
        $changed = $this->broadcasts->change($broadcast, $this->change);
        if ($changed instanceof Refusal) {
            throw new \LogicException('The change beside the send was refused: '.$changed->devMessage);
        }

        return $broadcast;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
