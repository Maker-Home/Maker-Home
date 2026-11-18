<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\Events\Teaching;
use App\Contracts\People\PersonPhotoFiles;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventRules;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo an instructor of an event gave, as the file (docs/design.md EVT-11, MEM-13, SEC-17): the
 * photo a class's page shows beside each instructor's name, so a person signing up sees who teaches it.
 * It is given to every caller who may read the event whole, signed in or not, while the person teaches
 * the event; it is never the orientation photo. A draft, a private event, an event for members to a
 * caller outside its audience, a person who does not teach it and an instructor who gave no photo are all
 * not found, the same in every case.
 */
final readonly class ReadEventInstructorPhoto
{
    /**
     * @param  EventAudiences  $audiences  Whether the caller is a member, asked once.
     * @param  EventRules  $rules  Who the event is for.
     * @param  Teaching  $teaching  Whether the person teaches the event.
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     */
    public function __construct(
        private EventAudiences $audiences,
        private EventRules $rules,
        private Teaching $teaching,
        private PersonPhotoFiles $photos,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which names the caller, marked where the photo is withheld.
     * @param  Event  $eventId  The event the path names.
     * @param  Person  $personId  The instructor the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the caller may not read the
     *                                    event whole, the person does not teach it or gave no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Event $eventId, Person $personId): StoredFileDownload|Refusal
    {
        $readable = $eventId->published_at !== null && ! $eventId->private
            && ($this->rules->of([$eventId])[$eventId->id]->whoCanCome->audience !== EventAudience::Members || $this->audiences->viewerOf(Caller::of($request))->isMember());
        if (! $readable || ! $this->teaching->teachesEvent($personId->id, $eventId->id)) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->photos->givenDownload($personId);
    }
}
