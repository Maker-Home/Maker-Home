<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\TeachingOffers\AcceptTeachingOfferRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\TeachingOffers\TeachingOffer as TeachingOfferRecord;
use App\Services\TeachingOffers\TeachingOfferAnswers;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Accept an offer to teach (docs/design.md EVT-18, W-51 step 4): an admin who manages events accepts an
 * offer from the admins' list. For a class, the instructor is put on it; for a course, a draft class of the
 * course is made at the start chosen, with the instructor on it, which the admin then publishes. The
 * instructor is told. The answer names the class.
 */
final readonly class AcceptTeachingOffer
{
    /**
     * @param  TeachingOffers  $offers  Accepts it.
     * @param  TeachingOfferAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who accepts it.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Accept it.
     *
     * @param  AcceptTeachingOfferRequest  $request  For an offer for a course, the class to make.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal: `offerEnded` for an offer ended already; `malformed` for an
     *                               offer for a course with no start, a field sent for an offer for a class,
     *                               or a meeting with no end and no length to take it from;
     *                               `unknownReference` for an area not offered; `areaClash` for a start
     *                               at a time the area is held, unless a double booking is allowed;
     *                               `notCourseInstructor` for an instructor taken off the course's list
     *                               since; `eventCanceled` for a class canceled since.
     */
    public function __invoke(AcceptTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        $accepted = $this->offers->accept($teachingOfferId, $by, $request->acceptance());

        return $accepted instanceof Refusal ? $accepted : $this->answers->of([$accepted])[0];
    }
}
