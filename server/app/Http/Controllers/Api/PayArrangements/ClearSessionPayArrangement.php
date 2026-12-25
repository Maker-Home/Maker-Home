<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Programs\ClassOnly;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear a session's own pay arrangement and its shares (INS-3), so it follows its program's
 * again with equal parts. Refused as setting one is. The answer is the session as its read gives it, with what is in force then
 * and its new tag.
 */
final readonly class ClearSessionPayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Clears it.
     * @param  SessionReadResources  $resources  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private SessionReadResources $resources,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The caller.
     * @param  Session  $sessionId  The class the path names.
     * @return SessionResource|Refusal A refusal: `sessionCanceled`; `attendanceSubmitted`.
     */
    public function __invoke(Request $request, Session $sessionId): SessionResource|Refusal
    {
        $notAClass = ClassOnly::ofSession($sessionId);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $cleared = $this->arrangements->clearForSession($sessionId);
        if ($cleared instanceof Refusal) {
            return $cleared;
        }

        return $this->resources->of([$sessionId], Caller::of($request))[0];
    }
}
