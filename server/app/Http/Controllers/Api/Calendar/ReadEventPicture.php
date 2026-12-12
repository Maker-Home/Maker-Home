<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Enums\Events\EventAudience;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventPictures;
use App\Services\Events\EventRules;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an event's picture, as the file (docs/design.md EVT-38, EVT-2, SEC-17): the picture the event's page,
 * the calendar and each place it is posted show. It is given to every caller who may read the event whole,
 * signed in or not, by the rule an instructor's photo on the event's page is given by: a published event that
 * is not private, and of an event for members only to a caller in its audience; and any event to a caller
 * who reads every event, as its read answers them. Otherwise a draft, a private event, an
 * event for members to a caller outside its audience, and a picture since replaced or removed are all not
 * found, the same in every case. Its bytes never change under its id. A class's picture is its course's,
 * given here by the course picture's id to exactly those who read the class whole.
 */
final readonly class ReadEventPicture
{
    /**
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event.
     * @param  EventRules  $rules  Who the event is for.
     * @param  EventPictures  $pictures  Gives the picture.
     */
    public function __construct(
        private EventAudiences $audiences,
        private EventRules $rules,
        private EventPictures $pictures,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The request, which names the caller, marked where the picture is withheld.
     * @param  Event  $eventId  The event the path names.
     * @param  EventPicture|CoursePicture  $eventPictureId  Its picture the path names: a general event's
     *                                                      own, or a class's course's.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the caller may not read the
     *                                    event whole; `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Event $eventId, EventPicture|CoursePicture $eventPictureId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        $readable = ($eventId->published_at !== null && ! $eventId->private
            && ($this->rules->of([$eventId])[$eventId->id]->whoCanCome->audience !== EventAudience::Members || $this->audiences->viewerOf($caller)->isMember()))
            // A caller who reads every event reads it whole, as its read answers them; only then is that a use.
            || $this->audiences->readsEveryEventInUse($caller);
        if (! $readable) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->pictures->download($eventPictureId);
    }
}
