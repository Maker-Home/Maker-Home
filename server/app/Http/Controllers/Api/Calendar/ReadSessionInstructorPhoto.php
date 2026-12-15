<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\Sessions\ProgramAudience;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo an instructor of a session gave, as the file (docs/design.md EVT-11, MEM-13, SEC-17): the
 * photo a session's page shows beside each instructor's name, so a person signing up sees who teaches it.
 * It is given to every caller who may read the session whole, signed in or not, for each person named on
 * the session as one who teaches it, as the page names them: a session nobody registers for here, a canceled
 * one and a session over and submitted among them, and of any session to a caller who reads every session, as its
 * read answers them. It is never the private photo. Otherwise a draft, a private
 * session, a session for members to a caller outside its audience, a person not named on it and an
 * instructor who gave no photo are all not found, the same in every case.
 */
final readonly class ReadSessionInstructorPhoto
{
    /**
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session.
     * @param  SessionRules  $rules  Who the session is for.
     * @param  SessionInstructors  $instructors  Who is named on the session as teaching it.
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     */
    public function __construct(
        private ProgramAudiences $audiences,
        private SessionRules $rules,
        private SessionInstructors $instructors,
        private PersonPhotoFiles $photos,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which names the caller, marked where the photo is withheld.
     * @param  Session  $sessionId  The session the path names.
     * @param  Person  $personId  The instructor the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the caller may not read the
     *                                    session whole, the person is not named on it or gave no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Session $sessionId, Person $personId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        $readable = ($sessionId->published_at !== null && ! $sessionId->private
            && ($this->rules->of([$sessionId])[$sessionId->id]->whoCanCome->audience !== ProgramAudience::Members || $this->audiences->viewerOf($caller)->isMember()))
            // A caller who reads every session reads it whole, as its read answers them; only then is that a use.
            || $this->audiences->readsEverySessionInUse($caller);
        if (! $readable || ! in_array($personId->id, array_map(static fn (Person $person): int => $person->id, $this->instructors->of([$sessionId])[$sessionId->id] ?? []), true)) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->photos->downloadGivenPhoto($personId);
    }
}
