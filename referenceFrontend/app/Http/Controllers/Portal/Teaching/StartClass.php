<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/start`: Start class, on a class's card (docs/design.md
 * POR-12, INS-2): records when the signed-in person started the class (`startClass`), and goes back to the
 * card ({@see TeachingTime}).
 */
final readonly class StartClass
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
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        return $this->time->start($request, $eventId);
    }
}
