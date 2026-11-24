<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\TeachingOffer;
use App\ApiClient\TeachingOfferStatus;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand/offers`: the Offers tab of Class demand (docs/design.md EVT-18,
 * listTeachingOffers): each open offer to teach, paged by the API's cursor and narrowed to one course
 * where the query names it (`courseId`, from a course's page), each row its own anchor, so a queue's item
 * leads to it. Accept, for an offer for a class, asks first in the confirm box; for an offer for a
 * course it opens its form ({@see ShowAcceptOffer}). The instructor's name leads to their page where the
 * person may open people. Decline asks the reason. Each sends the key its row
 * drew, so a second press decides it once; both are drawn disabled for a person who may not decide offers.
 */
final readonly class ShowOffers
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's, a class's or an instructor's name leads.
     * @param  IdempotencyKeys  $keys  The key each row's forms carry.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the course and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $courseId = FormInput::query($request, 'courseId');
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listTeachingOffers(courseId: $courseId, status: TeachingOfferStatus::Open, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listTeachingOffers', ClassDemandTabs::TITLE);
        }
        $keys = [];
        foreach ($listed->items as $offer) {
            $keys[$offer->id] = [
                'accept' => $this->keys->forForm($request, AcceptOffer::form($offer->id)),
                'decline' => $this->keys->forForm($request, DeclineOffer::form($offer->id)),
            ];
        }

        return new Response($this->views->make('admin.classDemand.offers', [
            'listed' => $listed,
            'courseId' => $courseId,
            'keys' => $keys,
            'disabledTabs' => $this->tabs->disabled(),
            'mayDecide' => $this->access->holds(PermissionKey::EventsTeachingOfferDecide),
            'courseLinks' => $this->links->courses(array_map(static fn (TeachingOffer $offer): string => $offer->course->id, $listed->items)),
            'classLinks' => $this->links->classes(array_map(static fn (TeachingOffer $offer): ?string => $offer->event?->id, $listed->items)),
            'personLinks' => $this->links->people(array_map(static fn (TeachingOffer $offer): ?string => $offer->person?->id, $listed->items)),
        ])->render());
    }
}
