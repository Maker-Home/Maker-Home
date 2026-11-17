<?php

declare(strict_types=1);

namespace Tests\Support\Blasts;

use App\Contracts\PathRecordResolver;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastBook;
use App\Support\Blasts\BlastChange;
use App\Support\Refusal;

/**
 * Resolves `blastId` as the blasts part does, then changes the blast through its book before the
 * permission step and the operation are reached: the order of two requests at once in which a change
 * commits just after the other request read the blast, made the same each time.
 */
final readonly class BlastChangedAfterRead implements PathRecordResolver
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastChange  $change  The change made once the blast is read.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastChange $change,
    ) {}

    /**
     * The blast an id names, as it was read before the change.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     *
     * @throws \LogicException When the change is refused, which a draft's change never is.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Blast
    {
        $blast = $this->blasts->find($value);
        if ($blast === null) {
            return null;
        }
        $changed = $this->blasts->change($blast, $this->change);
        if ($changed instanceof Refusal) {
            throw new \LogicException('The change beside the send was refused: '.$changed->devMessage);
        }

        return $blast;
    }
}
