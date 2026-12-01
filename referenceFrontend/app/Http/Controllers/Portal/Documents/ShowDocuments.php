<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Document;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationSort;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/documents`: the documents for the person (docs/design.md POR-15, CNT-7, EVT-11), in parts,
 * each drawn only where it has rows, from two calls whatever their rows:
 *
 * - **Documents for you:** the documents listed in the menu that the person may read (`listDocuments`), by
 *   title, a page of them at a time with a link to the next.
 * - **A card for each course** the person took, and then the links of the general events they took, from
 *   one page of their registrations (`listPersonEventRegistrations`, the newest made first), as
 *   {@see DocumentsForYou} sorts them. Each card is a `<details>`, the first {@see self::OPEN} open, and
 *   every one while a search narrows them; where the answer has a next cursor, "Show older classes" draws
 *   the next page in place.
 *
 * Once the page holds more than {@see self::SEARCH_FROM} documents and links together, it offers a search by
 * title: a form that reloads the page with the term, in place where script runs, and narrows every part
 * to what has the term. With nothing it says so; a refusal is drawn in the API's words.
 */
final readonly class ShowDocuments
{
    /** The page's title. */
    public const string TITLE = 'Documents';

    /** The query's field that carries the cursor of the next page of the list. */
    public const string CURSOR_FIELD = 'cursor';

    /** The query's field that carries the cursor of the person's older registrations. */
    public const string CLASSES_FIELD = 'classesCursor';

    /** The query's field that carries the search term. */
    public const string SEARCH_FIELD = 'search';

    /** How many documents one page of the list shows. */
    public const int PAGE_SIZE = 50;

    /** How many registrations one page reads: the list's most. */
    public const int CLASSES_PAGE = 200;

    /** How many course cards are drawn open. */
    public const int OPEN = 5;

    /** How many documents and links the page holds before it offers its search. */
    public const int SEARCH_FROM = 10;

    /** The part every press of the page redraws: the search and every part of the list. */
    public const string LIST = 'documentsList';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  DocumentsForYou  $forYou  The course cards and the general events, from the registrations.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private PortalPerson $person,
        private DocumentsForYou $forYou,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query may carry the cursors and the search term.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $term = trim(FormInput::query($request, self::SEARCH_FIELD) ?? '');
        $cursor = FormInput::query($request, self::CURSOR_FIELD);
        $classesCursor = FormInput::query($request, self::CLASSES_FIELD);
        $documents = $this->pool->listDocuments(inMenu: true, cursor: $cursor, limit: self::PAGE_SIZE, returnTotalSize: true)->answer();
        $token = $this->person->token();
        $registrations = $token instanceof CurrentToken
            ? $this->pool->listPersonEventRegistrations($token->person->id, sort: RegistrationSort::MinusCreatedAt, cursor: $classesCursor, limit: self::CLASSES_PAGE, returnTotalSize: true)->answer()
            : $token ?? PortalRefusals::unreadable();
        $general = $documents instanceof Refusal ? [] : $documents->items;
        $taken = $registrations instanceof Refusal ? [] : $registrations->items;
        $parts = $this->forYou->of($taken, $term);

        return new Response($this->views->make('portal.documents.index', [
            'documents' => array_values(array_filter($general, static fn (Document $document): bool => DocumentsForYou::has($document->title, $term))),
            'nextCursor' => $documents instanceof Refusal ? null : $documents->nextCursor,
            'refused' => $documents instanceof Refusal ? $this->refusals->forPerson($documents, 'listDocuments') : null,
            'courses' => $parts['courses'],
            'events' => $parts['events'],
            'cursor' => $cursor,
            'classesCursor' => $classesCursor,
            'olderCursor' => $registrations instanceof Refusal ? null : $registrations->nextCursor,
            'classesRefused' => $registrations instanceof Refusal ? $this->refusals->forPerson($registrations, 'listPersonEventRegistrations') : null,
            'term' => $term,
            'searchable' => count($general) + $this->forYou->count($taken) > self::SEARCH_FROM,
        ])->render());
    }
}
