<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEarning;
use App\ApiClient\InstructorEarningType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay`: the Waiting tab of the treasurer's page of instructor pay (docs/design.md
 * INS-4, INS-5, listInstructorEarnings): the lines that wait for approval, a page at a time by the API's
 * cursor, the oldest first, grouped under each class in the order its first line comes. A correction
 * names the line it corrects where that line is on the page or, where it is not, among the lines of its
 * class, which are read once for each such class; where that read is refused, it says Correction alone.
 * The tab is drawn from what its list declares ({@see WaitingList}): its address is read by the list's
 * reader, and over the lines stands the list's bar ({@see ListBars}) with Instructor and Class, sent by its
 * Apply, then Clear all; an address the reader had to mend is answered with a redirect to the address as
 * mended. Approve and Change amount are drawn for a person who
 * may manage instructor pay, and disabled for one who may not. Under the lines, the card Reimbursements waiting
 * (`listReimbursementRequests`, PAY-76, PAY-78): the requests that wait and name a class, oldest first, under the bar's
 * Instructor and Class, read in the page's first round beside the lines.
 */
final readonly class ShowWaitingEarnings
{
    /** The most lines of one class read to name the lines its corrections correct. */
    private const int CLASS_LINES = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     * @param  WaitingList  $list  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminAnswers $pages,
        private InstructorPayTabs $tabs,
        private Factory $views,
        private WaitingList $list,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives('listInstructorEarnings', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(WaitingList::ROUTE, WaitingList::OPERATION);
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
        $askedRequests = $this->list->requests($query);
        $listed = $this->list->page($query);
        $requests = $askedRequests->answer();
        $cursor = $query->get(ListDeclaration::CURSOR);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorEarnings', InstructorPayTabs::TITLE);
        }
        $groups = [];
        $read = [];
        foreach ($listed->items as $line) {
            $read[$line->id] = $line;
            // A line that waits is of pay, which always names its class; a reimbursement is approved as written.
            if ($line->event === null) {
                continue;
            }
            $groups[$line->event->id] ??= ['event' => $line->event, 'lines' => []];
            $groups[$line->event->id]['lines'][] = $line;
        }

        return new Response($this->views->make('admin.instructorPay.waiting', [
            'listed' => $listed,
            'cursor' => $cursor,
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'kept' => $query->withoutPage(),
            'groups' => array_values($groups),
            'read' => $this->withCorrected($listed->items, $read),
            'requests' => $requests instanceof Refusal ? null : $requests,
            'requestsRefused' => $requests instanceof Refusal ? ShownRefusal::of($requests) : null,
            'disabledTabs' => $this->tabs->disabled(),
        ])->render());
    }

    /**
     * The lines read, with those of each class whose corrections correct a line not on the page.
     *
     * @param  list<InstructorEarning>  $lines  The page's lines.
     * @param  array<string, InstructorEarning>  $read  The page's lines, by id.
     * @return array<string, InstructorEarning>
     */
    private function withCorrected(array $lines, array $read): array
    {
        $classes = [];
        foreach ($lines as $line) {
            if ($line->type === InstructorEarningType::Correction && $line->corrects !== null && $line->event !== null && ! isset($read[$line->corrects])) {
                $classes[$line->event->id] = true;
            }
        }
        // Each class's lines, asked together.
        $asked = [];
        foreach (array_keys($classes) as $eventId) {
            $asked[] = $this->pool->listInstructorEarnings(eventId: (string) $eventId, limit: self::CLASS_LINES);
        }
        foreach ($asked as $one) {
            $ofClass = $one->answer();
            if ($ofClass instanceof Refusal) {
                continue;
            }
            foreach ($ofClass->items as $line) {
                $read[$line->id] ??= $line;
            }
        }

        return $read;
    }
}
