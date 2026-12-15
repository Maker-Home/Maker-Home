<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Sessions\SessionChoices;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/demand/offers/{teachingOfferId}/accept`: the form that accepts an open offer to teach
 * a program (docs/design.md EVT-18, EVT-25, acceptTeachingOffer), a form's own page that the Offers tab
 * opens in a modal: the program and the instructor; Start, one of the starts offered or another typed;
 * End, needed where the program states no length and otherwise left to it; and Area, which the area
 * choices of the admin's session form offer. Over the choice of start, how many people are interested in
 * the program and the days and times that suit most of them, read from the program, drawn only where the
 * API gives the person the program's demand (docs/design.md EVT-20). It opens only for a person whose role
 * decides offers. An offer for a class has no form: it is accepted from its row.
 */
final readonly class ShowAcceptOffer
{
    /** The page's title. */
    public const string TITLE = 'Accept the offer';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OpenRecords  $records  Finds the offer.
     * @param  SessionChoices  $choices  The areas to choose from.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press makes no second class.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private OpenRecords $records,
        private SessionChoices $choices,
        private AdminResponses $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $teachingOfferId  The offer, from the path.
     *
     * @throws NotFoundHttpException Where no open offer for a program has that id.
     */
    public function __invoke(Request $request, string $teachingOfferId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('acceptTeachingOffer', self::TITLE);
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
        $program = $this->pool->readProgram($offer->program->id)->answer();

        return new Response($this->views->make('admin.demand.accept', [
            'offer' => $offer,
            'length' => $program instanceof Program ? $program->lengthSeconds : null,
            'demand' => $program instanceof Program ? $program->demand : null,
            'areas' => $this->choices->areas(),
            'idempotencyKey' => $this->keys->forForm($request, AcceptOffer::form($offer->id)),
        ])->render());
    }
}
