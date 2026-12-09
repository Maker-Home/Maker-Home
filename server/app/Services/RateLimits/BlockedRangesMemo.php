<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Support\RateLimits\IpRange;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The blocks that held when a request or a job first asked (docs/design.md SEC-7, SEC-29), each with its
 * end, read once, so every step of one request that asks whether an address is blocked reads the table
 * once. Whether a block still holds is worked out from its end at each ask. It is emptied at the end of
 * every request and after every job, and whenever a block is saved or deleted in this process or a
 * transaction is rolled back.
 */
final class BlockedRangesMemo
{
    /** @var ?list<array{0: IpRange, 1: ?CarbonImmutable}> Each block's range and end; null until read. */
    private ?array $kept = null;

    /**
     * The blocks, read by `$read` the first time.
     *
     * @param  Closure(): list<array{0: IpRange, 1: ?CarbonImmutable}>  $read  Reads each block that holds now, with its end.
     * @return list<array{0: IpRange, 1: ?CarbonImmutable}>
     */
    public function remember(Closure $read): array
    {
        return $this->kept ??= $read();
    }

    /**
     * Forget the blocks: the request or the job ended, or a block changed.
     */
    public function forget(): void
    {
        $this->kept = null;
    }
}
