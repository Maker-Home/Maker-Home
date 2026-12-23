<?php

declare(strict_types=1);

namespace Tests\Feature\Feedback;

use App\Http\Requests\Feedback\ReadFeedbackReportNeighborsRequest;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readFeedbackReportNeighbors (ADM-1, ADM-19): a feedback report's place in the list of
 * feedback reports, the newest first, as listing the reports gives it under the same filters. The reports on
 * either side are those beside it on the list's own pages, with its place and the list's total, each named
 * by the start of its message; a report the filters do not keep is answered as not in the list, and a
 * sender's id that names nobody lists nothing. Every caller the list answers steps through it, a personal
 * token and an integration key as a person holding the permission does; every caller the list refuses is
 * refused here in the same words and counted the same; and the call is refused for an id that names no
 * report and for a field of a page.
 */
final class ReadFeedbackReportNeighborsTest extends FeedbackTestCase
{
    public function test_the_reports_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_the_same_filters(): void
    {
        [$sender, $as] = $this->signedIn();
        $bug = (string) $this->send($this->report(['message' => "First  line\nof a bug."]), $as)->json('id');
        $idea = (string) $this->send($this->report(['type' => 'feature', 'message' => str_repeat('An idea. ', 30)]), $as)->json('id');
        $other = $this->sent(['message' => 'Another sender.']);
        $closed = $this->sent(['message' => 'Closed one.']);
        [, $admin] = $this->signedIn(self::WORKING);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$closed.'/close', ['status' => 'done'], $admin)->assertStatus(200);

        $this->assertStepsAsListed($admin, '', [$bug, $idea, $other, $closed], 'no filter');
        $this->assertStepsAsListed($admin, 'status=new', [$bug, $idea, $other], 'the new ones');
        $this->assertStepsAsListed($admin, 'senderId='.$sender->public_id, [$bug, $idea], 'one sender');
        $this->assertStepsAsListed($admin, 'type=bug&senderId='.$sender->public_id, [$bug], 'one sender\'s bugs');

        $middle = $this->neighborsOf($idea, $admin)->assertStatus(200);
        $this->assertSame(['Another sender.', 'First line of a bug.'], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by the start of its message, folded.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $long = $this->neighborsOf($bug, $admin)->assertStatus(200)->json('previous.name');
        $this->assertSame(120, mb_strlen((string) $long));
        $this->assertStringEndsWith('…', (string) $long);

        $outside = $this->neighborsOf($closed, $admin, 'status=new')->assertStatus(200);
        $this->assertSame([false, null], [$outside->json('inList'), $outside->json('place')], 'A report the filters do not keep is not in the list.');
        $nobody = $this->neighborsOf($bug, $admin, 'senderId='.$this->unknownId()->value)->assertStatus(200);
        $this->assertSame([null, null, 0, false], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('totalSize'), $nobody->json('inList')], 'A sender who names nobody lists nothing.');
    }

    /**
     * Walk the list under a filter from its start, two to a page, until the page that passes the reports
     * given, and hold each of them to its place: the rows on either side, its place, the list's total, and an
     * answer that is not stored. The reports are the newest, so the list starts with them.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filters, as a query.
     * @param  list<string>  $reports  The reports' ids, the oldest first.
     * @param  string  $case  The case, for a failure.
     */
    private function assertStepsAsListed(array $headers, string $filter, array $reports, string $case): void
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/feedbackReports?limit=2&'.$filter.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $reports, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $this->assertSame(array_reverse($reports), array_slice($walked, 0, count($reports)), "{$case}: the newest first.");
        $total = (int) $this->callOperation('GET', '/api/v1/feedbackReports?limit=1&returnTotalSize=true&'.$filter, headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($reports as $report) {
            $place = array_search($report, $walked, true);
            $this->assertIsInt($place, "{$case}: {$report} is listed.");
            $placed = $this->neighborsOf($report, $headers, $filter)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$report}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$report}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$report}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }
    }

    /**
     * A report's place.
     *
     * @param  string  $reportId  The report's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filters, as a query.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $reportId, array $headers, string $filter = ''): TestResponse
    {
        $response = $this->callOperation('GET', '/api/v1/feedbackReports/'.$reportId.'/neighbors'.($filter === '' ? '' : '?'.$filter), headers: $headers);
        $this->app->forgetInstance(ReadFeedbackReportNeighborsRequest::class);

        return $response;
    }
}
