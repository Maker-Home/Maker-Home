<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Sessions\SessionsTestCase;
use Tests\Support\Lists\OrganizationDays;

/**
 * The admins' list of sessions as a report (docs/design.md REP-3, ADM-1, EVT-26): it gives the sessions the list
 * gives under the same filters, by the same names, in the list's order, and each cell as the list answers
 * that session: its title, type, program, start, place, state, audience, registration and who teaches
 * it, for a draft, a private session, a canceled one and a series alike. A preset of days gives what its two
 * days give; a run for a past day holds the sessions on file by its end; a filter the list refuses, and a
 * category not on file, find none; and a run costs the same statements for one session as for eleven.
 *
 * Sessions are made in a category of the test's own and looked for by it, since other tests of the run leave
 * sessions of their own.
 */
final class ManagedSessionListReportTest extends SessionsTestCase
{
    /** A session a person just comes to, which asks for no prices. */
    private const array FREE = ['registration' => SessionRegistration::None];

    /** How many sessions the test of a run's cost adds. */
    private const int MORE_EVENTS = 10;

    /** Every state, as the admins' list of sessions asks where none is chosen. */
    private const string EVERY_STATE = 'draft,published,private,canceled';

    public function test_the_report_gives_the_events_and_the_cells_the_list_gives_under_the_same_filters(): void
    {
        $category = $this->ground->category('Report category '.$this->ids->next()->value);
        $area = $this->ground->area('Report area '.$this->ids->next()->value);
        $program = $this->ground->membersProgram($this->money(2500));
        $this->sessions->event('Ignored', [$category], SessionFixture::area($area), $this->at(3), ['programId' => $program->id]);
        $this->sessions->event('Open night', [$category], SessionFixture::area($area), $this->at(1), [...self::FREE, 'audience' => ProgramAudience::Everyone]);
        $this->sessions->event('Draft night', [$category], null, $this->at(2), publish: false);
        $this->sessions->event('Long night', [$category], SessionFixture::area($area), $this->at(5), self::FREE, minutes: 600);
        $this->sessions->privateBooking($area, $category, $this->at(7));
        $canceled = $this->sessions->event('Canceled night', [$category], self::elsewhere(), $this->at(8), self::FREE);
        [, $canceler] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$canceled->public_id.'/cancel', ['reason' => 'Snow.'], $canceler)->assertStatus(200);
        $this->sessions->openNights($area, $category, $this->at(9), 3);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $base = ['categoryId' => $category->id];

        foreach ([$base, [...$base, 'state' => 'draft'], [...$base, 'state' => 'published'], [...$base, 'state' => 'private'], [...$base, 'state' => 'canceled'], [...$base, 'programId' => $program->id], [...$base, 'areaId' => $area->id], [...$base, 'needsTeacher' => 'false'], [...$base, 'from' => $this->day(2), 'until' => $this->day(4)], [...$base, 'search' => 'OPEN night']] as $filters) {
            $listed = $this->listedItems($filters, $admin);
            $rows = $this->rows($this->runReport($filters, $admin));
            $this->assertSame(array_map(self::cellsOf(...), $listed), $rows, 'The report keeps to the list, cell for cell, under '.json_encode($filters));
        }

        $this->assertSame(['Open night', 'Open night', 'Open night', 'Open night'], array_column($this->rows($this->runReport([...$base, 'search' => 'OPEN night'], $admin)), 'title'), 'The search keeps the events whose name holds its words, case ignored.');
        $rows = $this->rows($this->runReport($base, $admin));
        $this->assertSame(['Open night', 'Draft night', $program->name, 'Long night', 'Private booking', 'Canceled night', 'Open night', 'Open night', 'Open night'], array_column($rows, 'title'), 'By start, a draft, a private event, a canceled one and a series among them.');
        $this->assertSame(['private', true], [$rows[4]['state'], $rows[4]['private']]);
        $this->assertSame(['canceled', 'elsewhere'], [$rows[5]['state'], $rows[5]['placeType']]);
        $this->assertSame([null, null, 'draft'], [$rows[1]['placeType'], $rows[1]['place'], $rows[1]['state']]);
        $this->assertSame(['class', $program->name, 'area', $area->name, 'published', false], [$rows[2]['type'], $rows[2]['program'], $rows[2]['placeType'], $rows[2]['place'], $rows[2]['state'], $rows[2]['private']]);
        $this->assertNotNull($rows[2]['instructors'], 'A published class names who teaches it.');
    }

    public function test_a_preset_gives_what_its_two_days_give(): void
    {
        $category = $this->ground->category('Preset category '.$this->ids->next()->value);
        $area = SessionFixture::area($this->ground->area());
        $this->sessions->event('Days ago', [$category], $area, $this->at(1), self::FREE);
        $this->sessions->event('Yesterday', [$category], $area, $this->at(3), self::FREE);
        $this->sessions->event('Later', [$category], $area, $this->at(10), self::FREE);
        $this->travel(4)->days();
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $days = $this->app->make(OrganizationDays::class);

        $preset = $this->rows($this->runReport(['categoryId' => $category->id, 'datePreset' => 'last7Days'], $admin));
        $this->assertSame(['Days ago', 'Yesterday'], array_column($preset, 'title'));
        $this->assertSame($preset, $this->rows($this->runReport(['categoryId' => $category->id, 'from' => $days->day(-6), 'until' => $days->day()], $admin)));
    }

    public function test_a_run_for_a_past_day_holds_the_events_on_file_by_its_end(): void
    {
        $category = $this->ground->category('Past category '.$this->ids->next()->value);
        $area = SessionFixture::area($this->ground->area());
        $this->sessions->event('Early', [$category], $area, $this->at(10), self::FREE);
        $this->travel(2)->days();
        $this->sessions->event('Late', [$category], $area, $this->at(10), self::FREE);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $yesterday = CarbonImmutable::now()->subDay()->format('Y-m-d');

        $past = $this->callOperationFromRead('POST', '/api/v1/reports/managedSessionList/runs', ['on' => $yesterday, 'parameters' => ['categoryId' => $category->id]], $admin)->assertStatus(202);
        $this->assertSame(['Early'], array_column($this->rows($past), 'title'));
        $this->assertCount(2, $this->rows($this->runReport(['categoryId' => $category->id], $admin)), 'Today holds both.');
    }

    public function test_a_filter_the_list_would_refuse_and_a_category_not_on_file_find_nothing(): void
    {
        $category = $this->ground->category('Refused category '.$this->ids->next()->value);
        $this->sessions->event('Any', [$category], SessionFixture::area($this->ground->area()), $this->at(1), self::FREE);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->callOperation('GET', '/api/v1/sessions?categoryId=not-an-id', headers: $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport(['categoryId' => 'not-an-id'], $admin)));
        $this->assertSame([], $this->rows($this->runReport(['categoryId' => $this->unknownId()->value], $admin)), 'A category not on file keeps every event out, as the list does.');
        $this->assertSame([], $this->rows($this->runReport(['categoryId' => $category->id, 'from' => 'tomorrow'], $admin)));
    }

    public function test_a_run_costs_the_same_statements_for_one_event_as_for_eleven(): void
    {
        $category = $this->ground->category('Cost category '.$this->ids->next()->value);
        $area = SessionFixture::area($this->ground->area());
        $definition = $this->app->make(ReportDefinitions::class)->find('managedSessionList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->sessions->event('First', [$category], $area, $this->at(1), self::FREE);
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['categoryId' => $category->id]);
        // A first run asks once whether the tables a pending migration adds are there yet; the count is of a run after it.
        $definition->rows($query(), 10_000);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        foreach (range(1, self::MORE_EVENTS) as $index) {
            $this->sessions->event('More '.$index, [$category], $area, $this->at(1 + $index), self::FREE);
        }
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount(self::MORE_EVENTS + 1, $rows);
        $this->assertSame($before, $after, 'Ten more events take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    /**
     * Every session the list answers under some filters, every page followed, as the API answers each.
     *
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who lists them.
     * @return list<array<string, mixed>>
     */
    private function listedItems(array $filters, array $headers): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/sessions?'.http_build_query(['state' => self::EVERY_STATE, ...$filters, 'limit' => 200, ...($cursor === null ? [] : ['cursor' => $cursor])]), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $items[] = (array) $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * The cells a report's row would hold for one session the list answers, as the list answers it.
     *
     * @param  array<string, mixed>  $item  The session, as the list answers it.
     * @return array<string, mixed>
     */
    private static function cellsOf(array $item): array
    {
        $session = $item;
        /** @var ?array<string, mixed> $place */
        $place = $session['place'] ?? null;
        /** @var list<array<string, mixed>> $instructors */
        $instructors = $session['instructors'] ?? [];

        return [
            'title' => $session['title'],
            'type' => $session['type'] ?? null,
            'program' => $session['program']['name'] ?? null,
            'startsAt' => CarbonImmutable::parse((string) $session['startsAt'])->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'placeType' => $place['type'] ?? null,
            'place' => match ($place['type'] ?? null) {
                'area' => $place['area']['name'] ?? null,
                'elsewhere' => $place['words'] ?? null,
                default => null,
            },
            'state' => $item['state'],
            'private' => $item['private'],
            'audience' => $session['whoCanCome']['audience'],
            'registration' => $session['registration'] ?? null,
            'instructors' => $instructors === [] ? null : implode(', ', array_column($instructors, 'name')),
        ];
    }

    /**
     * A day from today, where the organization is, as the list takes it.
     *
     * @param  int  $days  How many days on.
     */
    private function day(int $days): string
    {
        return $this->app->make(OrganizationDays::class)->day($days);
    }

    /**
     * Run the report for today with some of its filters, answered as declared.
     *
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $filters, array $headers): TestResponse
    {
        $response = $this->callOperationFromRead('POST', '/api/v1/reports/managedSessionList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
