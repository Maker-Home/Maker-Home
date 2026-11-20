<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Directory\SetPersonPrivatePhotoRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\PersonPrivatePhotos;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's private photo, in place of the one they had (docs/design.md MEM-13, MEM-18,
 * SEC-17, EVT-1): the picture taken by the organization in person, by a permission that stands apart,
 * held by a role, or given for one person by the permission function to an instructor whose student the
 * person is through a course that lists the photo (members.courseField.set within it). Nobody sets their own, whatever they hold, and an integration key never sets its
 * maker's, since it acts within its maker's authority; nothing removes one: a wrong one is replaced. Its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted. Who took it is kept with it, a replacement's taker in place of the one
 * before: a person, or the integration key that took it (API-22). Until the migration that keeps the key
 * has run, a key is refused as unavailable. The person is answered as their read now gives them, with their new tag (API-26).
 */
final readonly class SetPersonPrivatePhoto
{
    /**
     * @param  PersonPrivatePhotos  $photos  Keeps the photo.
     * @param  ActedByCaller  $actors  Who takes it: the caller's person, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the record is the caller's own, or a key's maker's.
     * @param  KeyColumns  $keyColumns  Whether a photo keeps the key yet.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonPrivatePhotos $photos,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
        private PersonViews $views,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetPersonPrivatePhotoRequest  $request  The picture.
     * @param  PersonRecord  $personId  The person the path names.
     * @return Person|Refusal The person, as their read now gives them; A refusal with code `ownRecord` for the caller's own record, or a key's maker's; `fileRefused` for a picture of a type not taken, too
     *                        large or empty; `requestTooLarge` for a body past what one request may
     *                        carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                        arrived than the call stated, or for a key while the update that
     *                        keeps it has not run.
     */
    public function __invoke(SetPersonPrivatePhotoRequest $request, PersonRecord $personId): Person|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($caller->personId?->equals($personId->publicId()) === true || ($by !== null && $by->isKey() && $this->responsible->is($by, $personId->id))) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot set your own private photo. Another admin does.', 'The path names the caller\'s own record, and nobody sets their own private photo (MEM-13).');
        }
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'set private photos', ['person_private_photos.taken_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($personId, $sent, $by);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : Person::of($this->views->of($personId, $caller));
    }
}
