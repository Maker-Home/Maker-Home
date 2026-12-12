<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\RateLimits\RefusedPermissions;

/**
 * Counts refusals against callers for a test, keeping each in memory.
 */
final class RecordingRefusedPermissions implements RefusedPermissions
{
    /** @var list<string> Each refusal counted, by the caller's log name. */
    public array $counted = [];

    /**
     * Keep it.
     *
     * @param  string  $caller  The caller as the log names it.
     */
    #[\Override]
    public function countPermissionRefusal(string $caller): void
    {
        $this->counted[] = $caller;
    }
}
