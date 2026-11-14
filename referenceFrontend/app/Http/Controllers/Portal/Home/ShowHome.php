<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\MembershipList;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal`: the portal's home, made for a phone first (docs/design.md section 12, POR-1, POR-6): the
 * person's name, where their membership stands in plain words, and the cards later packages add
 * (App\Support\Portal\PortalSlots). The page also hands the name and the standing to the portal's own
 * script, which keeps them on the phone for the offline page (POR-3).
 *
 * The home is the shell every other page is reached from, so it always opens: what the API refused, the
 * record or the memberships, is told in the API's own words in the card it would have filled.
 */
final readonly class ShowHome
{
    /**
     * @param  PortalPerson  $person  Who is signed in, their record and their memberships.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $record = $this->person->record();
        $memberships = $record instanceof Person ? $this->person->memberships() : null;
        $told = $memberships instanceof MembershipList ? StandingWords::told($memberships->items) : null;

        return new Response($this->views->make('portal.home', [
            'person' => $record instanceof Person ? $record : null,
            'recordRefused' => $record instanceof Refusal ? $this->refusals->forPerson($record, 'readPerson') : null,
            'membershipsRefused' => $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'listPersonMemberships') : null,
            'told' => $told,
            'standing' => $memberships instanceof MembershipList ? StandingWords::sentence($told) : null,
        ])->render());
    }
}
