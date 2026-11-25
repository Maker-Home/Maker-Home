<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a person's photo (docs/design.md MEM-13): its file and its record, and with them its place in
 * the website directory. A person the caller may not see is refused; a photo that is not there is not found.
 * The person is answered as their read now gives them, with their new tag (API-26).
 */
final readonly class RemovePersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Removes the photo.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonPhotos $photos,
        private PersonViews $views,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  PersonRecord  $personId  The person the path names.
     * @return Person|Refusal The person, as their read now gives them; a refusal with code `notFound` where the person has no photo.
     */
    public function __invoke(Request $request, PersonRecord $personId): Person|Refusal
    {
        return $this->photos->remove($personId) ? Person::of($this->views->of($personId, Caller::of($request))) : StandardRefusals::notFound();
    }
}
