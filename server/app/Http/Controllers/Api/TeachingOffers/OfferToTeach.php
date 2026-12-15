<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Http\Requests\TeachingOffers\OfferToTeachRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\People\Person;
use App\Services\TeachingOffers\TeachingOfferResources;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Refusal;

/**
 * Offer to teach (docs/design.md EVT-18, W-51): one of a program's instructors offers, for themselves, to
 * teach the program while it needs a teacher, with the dates they can, or to teach a session of it that is
 * coming with no instructor, from the member's page of what needs a teacher. The admins who run events are
 * told.
 */
final readonly class OfferToTeach
{
    /**
     * @param  TeachingOffers  $offers  Makes the offer.
     * @param  TeachingOfferResources  $resources  The answer.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferResources $resources,
    ) {}

    /**
     * Offer.
     *
     * @param  OfferToTeachRequest  $request  The program with its starts, or the class, and the note.
     * @param  Person  $personId  The person the path names, who offers for themselves.
     * @return TeachingOffer|Refusal A refusal: `unknownReference` for a program not offered or a class not
     *                               found; `invalidArgument` for a start not later than now; `notProgramInstructor`
     *                               for a person not on the program's list of instructors;
     *                               `teacherNotNeeded` for a program or a class that needs no teacher now;
     *                               `alreadyOffered` for a second open offer for it.
     */
    public function __invoke(OfferToTeachRequest $request, Person $personId): TeachingOffer|Refusal
    {
        $made = $this->offers->offer($personId, $request->offer());

        return $made instanceof Refusal ? $made : $this->resources->of([$made])[0];
    }
}
