<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Events\EventChoices;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/classDemand/offers/{teachingOfferId}/accept`: the form that accepts an open offer to teach
 * a course (docs/design.md EVT-18, EVT-25, acceptTeachingOffer), a form's own page that the Offers tab
 * opens in a modal: the course and the instructor; Start, one of the starts offered or another typed;
 * End, needed where the course states no length and otherwise left to it; and Area, which the area
 * choices of the admin's event form offer. Over the choice of start, how many people are interested in
 * the course and the days and times that suit most of them, read from the course, drawn only where the
 * API gives the person the course's demand (docs/design.md EVT-20). It opens only for a person whose role
 * decides offers. An offer for a class has no form: it is accepted from its row.
 */
final readonly class ShowAcceptOffer
{
    /** The page's title. */
    public const string TITLE = 'Accept the offer';

    /**
     * @param  OpenRecords  $records  Finds the offer.
     * @param  ApiClient  $api  The API, for the course's length and its demand.
     * @param  EventChoices  $choices  The areas to choose from.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press makes no second class.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OpenRecords $records,
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $teachingOfferId  The offer, from the path.
     *
     * @throws NotFoundHttpException Where no open offer for a course has that id.
     */
    public function __invoke(Request $request, string $teachingOfferId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsTeachingOfferDecide, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $offer = $this->records->offer($teachingOfferId);
        if ($offer instanceof Refusal) {
            return $this->pages->refusedPage($offer, 'listTeachingOffers', self::TITLE);
        }
        if ($offer === null || $offer->starts === []) {
            throw new NotFoundHttpException;
        }
        $course = $this->api->readCourse($offer->course->id);

        return new Response($this->views->make('admin.classDemand.accept', [
            'offer' => $offer,
            'length' => $course instanceof Course ? $course->lengthSeconds : null,
            'demand' => $course instanceof Course ? $course->demand : null,
            'areas' => $this->choices->areas(),
            'idempotencyKey' => $this->keys->forForm($request, AcceptOffer::form($offer->id)),
        ])->render());
    }
}
