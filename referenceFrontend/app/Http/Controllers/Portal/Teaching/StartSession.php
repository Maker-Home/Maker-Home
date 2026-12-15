<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{sessionId}/start`: Start class, on a class's card (docs/design.md
 * POR-12, INS-2): records when the signed-in person started the class (`startTimeEntry`), and goes back to the
 * card ({@see TeachingTime}).
 */
final readonly class StartSession
{
    /**
     * @param  TeachingTime  $time  The person's own time at the class.
     */
    public function __construct(
        private TeachingTime $time,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        return $this->time->start($request, $sessionId);
    }
}
