<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\HoldingsCache;
use App\Support\Api\Caller;
use App\Support\Permissions\PersonHoldings;
use Closure;

/**
 * What a caller's roles and certifications give, worked out once for each caller and kept only as long
 * as that caller lives (docs/design.md PRM-11, SEC-21): one request, or one job. So a change of role, and
 * a certification that stops counting, take effect on the next request, and the answers of one request
 * agree with each other. Every change of a role or a holding in this process, of a role or of a
 * certification, forgets everything kept, so the next question reads the change, and forgets what the
 * makers of keys hold too ({@see KeyMakerHoldingsMemo}), since a key's maker holds by the same roles.
 */
final class HoldingsMemo implements HoldingsCache
{
    /** @var \WeakMap<Caller, PersonHoldings> */
    private \WeakMap $kept;

    /**
     * Start with nothing kept.
     *
     * @param  KeyMakerHoldingsMemo  $keyMakers  What the makers of keys hold, forgotten with this.
     */
    public function __construct(private readonly KeyMakerHoldingsMemo $keyMakers)
    {
        $this->kept = new \WeakMap;
    }

    /**
     * The caller's holdings, worked out by `$work` the first time.
     *
     * @param  Caller  $caller  The caller.
     * @param  Closure(): PersonHoldings  $work  Works them out.
     */
    public function remember(Caller $caller, Closure $work): PersonHoldings
    {
        return $this->kept[$caller] ??= $work();
    }

    /**
     * Forget everything kept: a role or a holding has changed.
     */
    #[\Override]
    public function forget(): void
    {
        $this->kept = new \WeakMap;
        $this->keyMakers->forget();
    }
}
