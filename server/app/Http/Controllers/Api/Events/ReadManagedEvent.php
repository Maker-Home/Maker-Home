<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read any event, a draft or a private one included (docs/design.md ADM-1, EVT-26, EVT-29): what the
 * calendar answers for it, and its state, its online link, when it was made, the first event of its run
 * and the day that run ends. A caller who may read its roster is told its attendance as the calendar
 * tells it, and whether they may take it.
 */
final readonly class ReadManagedEvent
{
    /**
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * The event.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     */
    public function __invoke(Request $request, Event $eventId): ManagedEvent
    {
        $caller = Caller::of($request);

        return $this->answers->managed([$eventId], $this->audiences->viewerOf($caller), $caller)[0];
    }
}
