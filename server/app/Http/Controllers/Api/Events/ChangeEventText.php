<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Events\ChangeEventTextRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change the text about a general event (docs/design.md EVT-11, EVT-1): its description, and nothing else
 * of it, so its price, its seats, its refund terms, whether it is private and where it is posted stay as
 * they are. It is the one change of a general event its instructor makes besides its picture. The change
 * is made as changeEvent makes it: audited with who made it, and a change to a published event announces
 * `event.changed`, which each place it is posted takes. A canceled event changes no more. A class has no
 * description of its own: it is its course's, changed with changeCourseText, so a class is refused
 * outright.
 */
final readonly class ChangeEventText
{
    /** What a person reads where a class's own description is sent. */
    public const string ON_THE_COURSE = 'A class\'s description is its course\'s. Change it on the course.';

    /**
     * @param  EventBook  $book  The events.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventBook $book,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeEventTextRequest  $request  The text.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `setOnTheCourse` naming `description` for a class;
     *                              `eventCanceled` for a canceled event.
     */
    public function __invoke(ChangeEventTextRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        if ($eventId->course_id !== null) {
            return new Refusal(RefusalCode::SetOnTheCourse, self::ON_THE_COURSE, 'A class has no description of its own: its description is its course\'s, changed with changeCourseText.', ['description' => self::ON_THE_COURSE]);
        }
        $caller = Caller::of($request);
        $event = $this->book->change($eventId, $request->facts());

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf($caller), $caller)[0];
    }
}
