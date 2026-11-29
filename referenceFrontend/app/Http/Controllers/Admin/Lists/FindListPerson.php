<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\ListFilterType;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/listViews/people`: "Find a person…", the kit's search of the roll for a list's filter of a
 * person (docs/design.md ADM-1), from that filter's pill on the list's bar, which opens it in a modal. It
 * takes the list's address as the bar has it (`from`), read by the registered lists, and the field of the
 * filter (`field`), which must be a filter of a person of that list whose field the person is shown;
 * anything else is answered as a list not found. Its box is Name or email, a GET form to this page, and
 * the roll is searched by those words (listPeople), ten at a time by its own cursor, only once something
 * is typed; a refused search is shown under the box. Each person found, the person themselves among them,
 * is a link to the list's address with the field set to their id, at its first page, the open view kept,
 * so with script off it opens the list with the person set, as a view does.
 */
final readonly class FindListPerson
{
    /** The page's title. */
    public const string TITLE = 'Find a person';

    /** The query's name of the filter's field. */
    public const string FIELD = 'field';

    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  ListRegistry  $lists  The registered lists.
     * @param  ListBars  $bars  Whether the person is shown the filter.
     * @param  ListViewForms  $forms  The list's open view, and the page for a list not found.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  UrlGenerator  $urls  The list's address with the person set.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private ListRegistry $lists,
        private ListBars $bars,
        private ListViewForms $forms,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address, the field, the words and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $field = FormInput::query($request, self::FIELD);
        if ($field === null) {
            return $this->forms->noList(self::TITLE);
        }
        $list = null;
        $filter = null;
        foreach ($this->lists->allAt(FormInput::query($request, ListAddress::FIELD)) as $read) {
            $found = in_array($field, $read->list->routeParameters, true) ? null : $read->list->filterOf($field);
            if ($found !== null && $found->type === ListFilterType::Person && $found->field === $field && $this->bars->shows($found)) {
                [$list, $filter] = [$read, $found];
                break;
            }
        }
        if ($list === null || $filter === null) {
            return $this->forms->noList(self::TITLE);
        }
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->api->listPeople($find, cursor: FormInput::query($request, self::CURSOR), limit: self::FEW, returnTotalSize: true);
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;
        $view = $this->forms->viewOf($list);
        $links = [];
        foreach ($found instanceof Refusal || $found === null ? [] : $found->items as $person) {
            $links[$person->id] = $this->urls->route($list->list->routeName, [
                ...$list->routeParameters,
                ...$list->query->with([$field => $person->id]),
                ...($view === null ? [] : [ListDeclaration::VIEW => $view]),
            ]);
        }

        return new Response($this->views->make('admin.lists.findPerson', [
            'from' => $list->address,
            'field' => $field,
            'back' => $this->forms->back($list),
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'links' => $links,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
