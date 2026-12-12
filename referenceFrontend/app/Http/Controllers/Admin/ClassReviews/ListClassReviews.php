<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassReviews;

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
 * `GET /admin/classReviews`: the Class reviews page (docs/design.md EVT-47, ADM-1, listClassReviews), every
 * review asked, the newest first, drawn from what the list declares ({@see ClassReviewList}): its address is
 * read by the list's reader, and the API is asked with that, paged by its cursor. Over the list stands the
 * list's bar ({@see ListBars}): Views, with Answered and May be quoted, the filters Course, Status, May be
 * quoted and Answered, and Clear all. An address the reader had to mend is answered with a redirect to the
 * address as mended. A row opens its review in the modal ({@see ShowClassReview}). A refusal of the list is
 * the refused page.
 */
final readonly class ListClassReviews
{
    /** The page's title. */
    public const string TITLE = 'Class reviews';

    /**
     * @param  CurrentPerson  $person  Who is calling, read first.
     * @param  ClassReviewList  $reviews  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $person,
        private ClassReviewList $reviews,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->person->token();
        $list = $this->lists->named(ClassReviewList::ROUTE, ClassReviewList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $reviews = $this->reviews->page($query);
        if ($reviews instanceof Refusal) {
            return $this->pages->refusedPage($reviews, ClassReviewList::OPERATION, self::TITLE);
        }

        return new Response($this->views->make('admin.classReviews.index', [
            'reviews' => $reviews,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }
}
