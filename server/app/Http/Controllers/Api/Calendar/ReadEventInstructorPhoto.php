<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRules;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo an instructor of an event gave, as the file (docs/design.md EVT-11, MEM-13, SEC-17): the
 * photo a class's page shows beside each instructor's name, so a person signing up sees who teaches it.
 * It is given to every caller who may read the event whole, signed in or not, for each person named on
 * the event as one who teaches it, as the page names them: an event nobody registers for here, a canceled
 * one and a class over and submitted among them, and of any event to a caller who reads every event, as its
 * read answers them. It is never the private photo. Otherwise a draft, a private
 * event, an event for members to a caller outside its audience, a person not named on it and an
 * instructor who gave no photo are all not found, the same in every case.
 */
final readonly class ReadEventInstructorPhoto
{
    /**
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event.
     * @param  EventRules  $rules  Who the event is for.
     * @param  EventInstructors  $instructors  Who is named on the event as teaching it.
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     */
    public function __construct(
        private EventAudiences $audiences,
        private EventRules $rules,
        private EventInstructors $instructors,
        private PersonPhotoFiles $photos,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which names the caller, marked where the photo is withheld.
     * @param  Event  $eventId  The event the path names.
     * @param  Person  $personId  The instructor the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the caller may not read the
     *                                    event whole, the person is not named on it or gave no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Event $eventId, Person $personId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        $readable = ($eventId->published_at !== null && ! $eventId->private
            && ($this->rules->of([$eventId])[$eventId->id]->whoCanCome->audience !== EventAudience::Members || $this->audiences->viewerOf($caller)->isMember()))
            // A caller who reads every event reads it whole, as its read answers them; only then is that a use.
            || $this->audiences->readsEveryEventInUse($caller);
        if (! $readable || ! in_array($personId->id, array_map(static fn (Person $person): int => $person->id, $this->instructors->of([$eventId])[$eventId->id] ?? []), true)) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->photos->downloadGivenPhoto($personId);
    }
}
