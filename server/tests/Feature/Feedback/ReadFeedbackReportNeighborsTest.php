<?php

declare(strict_types=1);

namespace Tests\Feature\Feedback;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Feedback\ReadFeedbackReportNeighborsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readFeedbackReportNeighbors (docs/design.md ADM-1, ADM-19): a feedback report's place in the list of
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

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $made = [$this->sent(['message' => 'One.']), $this->sent(['message' => 'Two.'])];
        [$viewer, $asViewer] = $this->signedIn(self::WORKING);
        $answered = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => $this->keyWith([Permission::SystemFeedbackReportView, Permission::MembersPersonView]),
        ];
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed($headers, '', $made, $who);
        }

        $narrowed = $this->callers->withPersonalToken($viewer, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn([Permission::MembersPersonView])[1], 403],
            'a person who may only close reports' => [$this->signedIn([Permission::SystemFeedbackReportClose, Permission::MembersPersonView])[1], 403],
            'a personal token whose person lacks it' => [$this->signedInWithPersonalToken()[1], 403],
            'an integration key without it' => [$this->keyWith([Permission::MembersPersonView]), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$narrowed, 403],
        ];
        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/feedbackReports', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($made[0], $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($made[0], $this->signedIn()[1])->assertJsonPath('error.permission', 'system.feedbackReport.view');

        [, $unseeing] = $this->signedIn([Permission::SystemFeedbackReportView]);
        $read = $this->callOperation('GET', '/api/v1/feedbackReports/'.$made[0], headers: $unseeing);
        $placed = $this->neighborsOf($made[0], $unseeing);
        $this->assertSame([$read->getStatusCode(), $read->json('error')], [$placed->getStatusCode(), $placed->json('error')], 'A caller who may not see the sender is answered as reading the report answers them.');
        $placed->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_unknown_report_is_not_found_and_the_read_takes_no_field_of_a_page(): void
    {
        $report = $this->sent();
        [, $as] = $this->signedIn(self::WORKING);
        $path = '/api/v1/feedbackReports/'.$report.'/neighbors';

        $this->callOperation('GET', '/api/v1/feedbackReports/'.$this->unknownId()->value.'/neighbors', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
            $this->app->forgetInstance(ReadFeedbackReportNeighborsRequest::class);
        }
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
        $answer = $this->callOperation('GET', '/api/v1/feedbackReports/'.$reportId.'/neighbors'.($filter === '' ? '' : '?'.$filter), headers: $headers);
        $this->app->forgetInstance(ReadFeedbackReportNeighborsRequest::class);

        return $answer;
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them and
     * may give a key what reads personal data.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
