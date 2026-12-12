<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violations`: the Violations page (docs/design.md VIO-10, ADM-1, listViolations), every violation,
 * the newest that happened first, drawn from what the list declares ({@see ViolationList}): its address is read
 * by the list's reader, and the API is asked with that, paged by its cursor. Over the list stands the list's
 * bar ({@see ListBars}): Views, with the built-in views Counting, At a threshold and Withdrawn, the Type and
 * Status filters, Add filter with the period, the person, whether at a threshold, the area and the tool, and
 * Clear all. An address the reader had to mend is answered with a redirect to the address as mended. A row
 * leads to the violation's page with the list's address, so that page steps through this list. A refusal of
 * the list is the refused page. A violation names its person by id alone, so the people of the page are read
 * together once the page is given, each once, for their names; one that cannot be read is called Person.
 */
final readonly class ListViolations
{
    /** The page's title. */
    public const string TITLE = 'Violations';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ViolationList  $violations  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  ApiPool  $pool  The people of the page, read together.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ViolationList $violations,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private ApiPool $pool,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(ViolationList::ROUTE, ViolationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself, with the organization, once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $violations = $this->violations->page($query);
        if ($violations instanceof Refusal) {
            return $this->pages->refusedPage($violations, ViolationList::OPERATION, self::TITLE);
        }

        $reads = [];
        foreach ($violations->items as $violation) {
            $reads[$violation->personId] ??= $this->pool->readPerson($violation->personId);
        }
        $people = [];
        foreach ($reads as $personId => $read) {
            $person = $read->answer();
            $people[$personId] = $person instanceof Person ? $person->displayName : null;
        }

        return new Response($this->views->make('admin.violations.index', [
            'violations' => $violations,
            'people' => $people,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }
}
