<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\InstructorApplication;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand/applications`: the Applications tab of Class demand (docs/design.md EVT-41,
 * ADM-1, listInstructorApplications): the instructor applications, paged by the API's cursor, each row its
 * own anchor, so a queue's item leads to it. It is drawn from what its list declares
 * ({@see ApplicationsList}): its address is read by the list's reader, and over the rows stands the list's
 * bar ({@see ListBars}): Views, with Open, which the tab opens, then Course and Status, sent by its Apply,
 * then Clear all. An address the reader had to mend is answered with a redirect to the address as mended.
 * An open application offers Accept, which asks first in the confirm box, and Decline, which asks the
 * reason; one decided says its status. Each sends the key its row drew,
 * so a second press decides it once; each is drawn disabled for a person who may not make its
 * call.
 */
final readonly class ShowApplications
{
    /**
     * @param  ApplicationsList  $applications  The list's calls to the API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's or a class's name leads.
     * @param  IdempotencyKeys  $keys  The key each row's forms carry.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApplicationsList $applications,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private IdempotencyKeys $keys,
        private ListRegistry $lists,
        private ListBars $bars,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives('listInstructorApplications', ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(ApplicationsList::ROUTE, ApplicationsList::OPERATION);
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
        $listed = $this->applications->page($query);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorApplications', ClassDemandTabs::TITLE);
        }
        $keys = [];
        foreach ($listed->items as $application) {
            $keys[$application->id] = [
                'accept' => $this->keys->forForm($request, AcceptApplication::form($application->id)),
                'decline' => $this->keys->forForm($request, DeclineApplication::form($application->id)),
            ];
        }

        return new Response($this->views->make('admin.classDemand.applications', [
            'listed' => $listed,
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'kept' => $query->withoutPage(),
            'keys' => $keys,
            'disabledTabs' => $this->tabs->disabled(),
            'courseLinks' => $this->links->courses(array_map(static fn (InstructorApplication $application): string => $application->course->id, $listed->items)),
        ])->render());
    }
}
