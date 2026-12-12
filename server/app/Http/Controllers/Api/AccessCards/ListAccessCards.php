<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccessCards;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's access cards (docs/design.md ACC-6, ACC-18): the member's Sign-in and security page
 * lists their own, and an admin's page of a person lists anyone's. Each card's name, when it was assigned
 * and, for one unassigned, when; the newest first, unassigned ones included. Never a number. Its first
 * page is also an include of the person's read, `accessCards`, whose cursor this list goes on from. A
 * person the caller may not see is refused exactly as an id that names nobody is refused them (SEC-10, R129).
 */
final readonly class ListAccessCards
{
    /**
     * @param  AccessCardsInclude  $cards  Builds a page, as the include of the person's read does.
     */
    public function __construct(private AccessCardsInclude $cards) {}

    /**
     * One page of the person's cards.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<AccessCard>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->cards->page($personId, $request->page());
    }
}
