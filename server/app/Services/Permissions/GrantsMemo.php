<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\GrantsCache;
use App\Support\Api\Caller;
use App\Support\Permissions\PersonGrants;
use Closure;

/**
 * What a caller's roles and certifications give, worked out once for each caller and kept only as long
 * as that caller lives (docs/design.md PRM-11, SEC-21): one request, or one job. So a change of role, and
 * a certification that stops counting, take effect on the next request, and the answers of one request
 * agree with each other. Every change of a role or a holding in this process, of a role or of a
 * certification, forgets everything kept, so the next question reads the change, and forgets what the
 * makers of keys hold too ({@see KeyMakerGrantsMemo}), since a key's maker holds by the same roles.
 */
final class GrantsMemo implements GrantsCache
{
    /** @var \WeakMap<Caller, PersonGrants> */
    private \WeakMap $kept;

    /**
     * Start with nothing kept.
     *
     * @param  KeyMakerGrantsMemo  $keyMakers  What the makers of keys hold, forgotten with this.
     */
    public function __construct(private readonly KeyMakerGrantsMemo $keyMakers)
    {
        $this->kept = new \WeakMap;
    }

    /**
     * The caller's holdings, worked out by `$work` the first time.
     *
     * @param  Caller  $caller  The caller.
     * @param  Closure(): PersonGrants  $work  Works them out.
     */
    public function remember(Caller $caller, Closure $work): PersonGrants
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
