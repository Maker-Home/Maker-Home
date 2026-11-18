<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Support\Api\Caller;
use Closure;

/**
 * The courses on whose list of instructors a caller's person is (docs/design.md CERT-11, EVT-20), for the
 * relationship `courseInstructor`, read once for each caller and kept only as long as that caller lives:
 * one request, or one job. So a page of courses costs the same statements however many of them the caller
 * teaches, the answers of one request agree with each other, and a change to a course's list takes effect
 * on the next request, as a change of role does ({@see HoldingsMemo}).
 */
final class CourseListsMemo
{
    /** @var \WeakMap<Caller, list<int>> */
    private \WeakMap $kept;

    /**
     * Start with nothing kept.
     */
    public function __construct()
    {
        $this->kept = new \WeakMap;
    }

    /**
     * The row keys of the caller's courses, worked out by `$work` the first time.
     *
     * @param  Caller  $caller  The caller.
     * @param  Closure(): list<int>  $work  Works them out.
     * @return list<int>
     */
    public function remember(Caller $caller, Closure $work): array
    {
        return $this->kept[$caller] ??= $work();
    }
}
