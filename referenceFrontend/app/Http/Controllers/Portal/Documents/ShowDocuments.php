<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationSort;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/documents`: the documents and links for the person (docs/design.md POR-15, CNT-2, CNT-7, EVT-11),
 * one list under a heading for each area, as {@see DocumentsByArea} groups them, from three answers: the documents
 * in the menu (`listDocuments`), the person's holdings (`listPersonCertificationHoldings`) and their registrations
 * (`listPersonRegistrations`, the newest made first), each a page of the list's most.
 *
 * Where the registrations go on, Show older reloads the page with one page more of them, in place, and the groups
 * grow: the page reads its first page and follows the cursor as many pages on as {@see self::OLDER_FIELD} asks.
 * Once the groups hold more than {@see self::SEARCH_FROM} items, it offers a search by title: a form that reloads
 * the page with the term, in place where script runs, and narrows every group. With nothing it says so; a refusal
 * is drawn in the API's words.
 */
final readonly class ShowDocuments
{
    /** The page's title, and its entry's words in the menu. */
    public const string TITLE = 'Documents and links';

    /** The query's field that carries how many pages of the registrations past the first are drawn. */
    public const string OLDER_FIELD = 'older';

    /** The query's field that carries the search term. */
    public const string SEARCH_FIELD = 'search';

    /** How many rows one page of each list reads: the lists' most. */
    public const int PAGE_SIZE = 200;

    /** The most pages of the registrations past the first that one draw reads. */
    public const int OLDER_MOST = 10;

    /** How many items the page holds before it offers its search. */
    public const int SEARCH_FROM = 10;

    /** The part every press of the page redraws: the search and the groups. */
    public const string LIST = 'documentsList';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  DocumentsByArea  $byArea  The groups, from the three answers.
     * @param  UrlGenerator  $urls  The address of Show older.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private PortalPerson $person,
        private DocumentsByArea $byArea,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query may carry the pages of older registrations and the search term.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $term = trim(FormInput::query($request, self::SEARCH_FIELD) ?? '');
        $older = min(self::OLDER_MOST, max(0, (int) (FormInput::query($request, self::OLDER_FIELD) ?? '0')));
        $documents = $this->pool->listDocuments(inMenu: true, limit: self::PAGE_SIZE);
        $token = $this->person->token();
        if ($token instanceof CurrentToken) {
            // The three are sent together.
            $holdings = $this->pool->listPersonCertificationHoldings($token->person->id, limit: self::PAGE_SIZE);
            $first = $this->pool->listPersonRegistrations($token->person->id, sort: RegistrationSort::MinusCreatedAt, limit: self::PAGE_SIZE);
            $holdings = $holdings->answer();
            $first = $first->answer();
        } else {
            $holdings = $first = $token ?? PortalRefusals::unreadable();
        }
        $documents = $documents->answer();
        [$registrations, $next, $registrationsRefused] = $this->registrations($first, $token instanceof CurrentToken ? $token->person->id : '', $older);
        $menu = $documents instanceof Refusal ? [] : $documents->items;
        $held = $holdings instanceof Refusal ? [] : $holdings->items;

        return new Response($this->views->make('portal.documents.index', [
            'groups' => $this->byArea->groups($menu, $held, $registrations, $term),
            'toSign' => $this->byArea->toSign($registrations),
            'refusals' => array_values(array_filter([
                $documents instanceof Refusal ? $this->refusals->forPerson($documents, 'listDocuments') : null,
                $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listPersonCertificationHoldings') : null,
                $registrationsRefused instanceof Refusal ? $this->refusals->forPerson($registrationsRefused, 'listPersonRegistrations') : null,
            ])),
            'olderHref' => $next ? $this->urls->route('portal.documents', array_filter([self::SEARCH_FIELD => $term, self::OLDER_FIELD => (string) ($older + 1)]), false) : null,
            'term' => $term,
            'searchable' => $this->byArea->count($menu, $held, $registrations) > self::SEARCH_FROM,
        ])->render());
    }

    /**
     * The person's registrations from the first page on, following the cursor as many pages on as asked, one call
     * after another; whether they go on past the last page read; and the refusal of the first page, where it was
     * refused. A later page refused ends the reading there.
     *
     * @param  RegistrationList|Refusal  $first  The first page, as answered.
     * @param  string  $personId  The person's id.
     * @param  int  $older  How many pages past the first to read.
     * @return array{0: list<Registration>, 1: bool, 2: ?Refusal}
     */
    private function registrations(RegistrationList|Refusal $first, string $personId, int $older): array
    {
        if ($first instanceof Refusal) {
            return [[], false, $first];
        }
        $items = $first->items;
        $cursor = $first->nextCursor;
        for ($read = 0; $read < $older && $cursor !== null; $read++) {
            $page = $this->pool->listPersonRegistrations($personId, sort: RegistrationSort::MinusCreatedAt, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return [$items, false, null];
            }
            $items = [...$items, ...$page->items];
            $cursor = $page->nextCursor;
        }

        return [$items, $cursor !== null, null];
    }
}
