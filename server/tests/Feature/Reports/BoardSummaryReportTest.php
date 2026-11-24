<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Recovery\RecoveryCause;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Plan;
use App\Models\Permissions\RoleGrant;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\Board\BoardSummaryReport;
use App\Support\ActedBy;
use App\Support\ClassDemand\ClassDemandSettings;
use App\Support\Memberships\NewMembership;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClassDemand\ClassDemandTestCase;

/**
 * The board summary (docs/design.md REP-4, REP-1, REP-2, REP-9, REP-10), run through the engine as a client
 * runs it and worked by its job, since it is heavy: each section's lines for the period and the period
 * before, each figure the figure its own report gives for the same days; the joins, departures and net
 * change by the one decider of standing; a period before today read as it stood then; a figure of money or
 * of classes empty for a reader without that section's permission for every record, and a line that names
 * a course or an account left out for them; and a steward kept
 * to one area refused. A test that reads the money and the classes of a
 * period moves the clock to a month of its own years ago, so those days hold only what it wrote.
 *
 * Its tests take seconds, so are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BoardSummaryReportTest extends ClassDemandTestCase
{
    /** What a reader of every section holds. */
    private const array READER = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyRecoveryCaseView, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsDemandView];

    /** @var list<string> The months the tests of the run started in, `Y-m`. */
    private static array $months = [];

    #[Group('slow')]
    public function test_each_section_gives_the_figures_of_its_own_report_for_the_period_and_the_period_before(): void
    {
        $first = $this->startAfresh();
        $this->settings->set(ClassDemandSettings::CLASSES, 1);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $plan = $this->fixture->plan();
        $this->fixture->inGoodStanding($plan);
        $this->ledgerRows->pay($this->ledgerRows->invoice($this->people->person(), [2500], InvoiceLineType::Donation, forId: $this->unknownId()->value));
        $this->openCase(1000);
        $course = $this->demandCourse();
        $this->filledClass($course, 24 * 12, 1);
        $this->travel(11)->days();
        $this->ledgerRows->pay($this->ledgerRows->invoice($this->people->person(), [4000], InvoiceLineType::Donation, forId: $this->unknownId()->value));
        $this->openCase(700);
        $this->travel(10)->days();
        $period = ['from' => $this->after($first, 10), 'to' => $this->after($first, 19)];
        $before = ['from' => $first, 'to' => $this->after($first, 9)];
        [, $reader] = $this->signedIn(self::READER);

        $board = $this->lines($this->runBoard($period, $reader));

        $this->assertSame([1, 1], $board['Members'][$plan->name.', good standing']);
        $income = [$this->incomeOf($period, $reader), $this->incomeOf($before, $reader)];
        $this->assertNotSame([], $income[0]);
        foreach (array_keys($income[0] + $income[1]) as $account) {
            $this->assertSame([$income[0][$account] ?? 0, $income[1][$account] ?? 0], $board['Income'][$account], $account);
        }
        $this->assertSame([array_sum($income[0]), array_sum($income[1])], $board['Income']['Total']);
        $recovery = [$this->allCauses($period, $reader), $this->allCauses($before, $reader)];
        $this->assertSame([1, 1], [$recovery[0]['opened'], $recovery[1]['opened']]);
        foreach (['Cases opened' => 'opened', 'Recovered' => 'recovered', 'Ended unpaid' => 'endedUnpaid', 'Still open' => 'stillOpen', 'Failed' => 'failedAmount', 'Recovered amount' => 'recoveredAmount', 'At risk' => 'atRisk', 'Lost' => 'lost'] as $line => $cell) {
            $this->assertSame([$recovery[0][$cell], $recovery[1][$cell]], $board['Failed payments'][$line], $line);
        }
        $activity = [$this->activityOf($period, $reader), $this->activityOf($before, $reader)];
        $this->assertSame([1, 0], $board['Classes']['Events held']);
        foreach (['Events held', 'Events canceled', 'Registrations', 'Checked in', 'No-shows'] as $line) {
            $this->assertSame([$activity[0][$line], $activity[1][$line]], $board['Classes'][$line], $line);
        }
        $this->assertSame([1, 0], $board['Classes'][BoardSummaryReport::NOT_MEETING_DEMAND.$course->name], 'Its last class began with a place waiting by the end of the period, and had not started by the end of the one before.');
    }

    #[Group('slow')]
    public function test_joins_departures_and_net_change_are_read_at_the_start_and_end_of_a_past_period(): void
    {
        $period = ['from' => $this->fixture->day(-20), 'to' => $this->fixture->day(-1)];
        [, $reader] = $this->signedIn(self::READER);
        $was = $this->lines($this->runBoard($period, $reader))['Members'];
        $plan = $this->fixture->plan();
        $this->paidFrom($plan, -10, 20);
        $this->paidFrom($plan, -50, -25);
        $this->paidFrom($plan, -18, -17);
        $this->paidFrom($plan, 0, 30);

        $now = $this->lines($this->runBoard($period, $reader))['Members'];

        $change = static fn (string $line): int => $now[$line][0] - $was[$line][0];
        $this->assertSame([1, 1, 0], [$change('Joins'), $change('Departures'), $change('Net change')], 'One joined, one lapsed, and one who did both is in neither count.');
        $this->assertSame([1, 0], $now[$plan->name.', good standing'], 'Only the one who joined stood good at the end; the one paid from today did not yet.');
        $this->assertSame([0, 1], $now[$plan->name.', grace'], 'The one who lapsed was in grace at the end of the period before.');
    }

    #[Group('slow')]
    public function test_a_reader_without_a_section_s_permission_is_given_its_lines_with_their_figures_empty(): void
    {
        $this->ledgerRows->pay($this->ledgerRows->invoice($this->people->person(), [2500], InvoiceLineType::Donation, forId: $this->unknownId()->value));
        $today = $this->app->make(MembershipDays::class)->today();
        $period = ['from' => $today, 'to' => $today];
        [, $noPayments] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $noEvents = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);

        $withoutPayments = $this->cellsOf($this->runBoard($period, $noPayments));
        $withoutEvents = $this->cellsOf($this->runBoard($period, $noEvents));

        $income = array_values(array_filter($withoutPayments, static fn (array $cells): bool => $cells['section'] === 'Income'));
        $this->assertNotSame([], $income);
        $this->assertSame([null], array_values(array_unique(array_column($income, 'amount'))));
        $this->assertNotSame([null], array_values(array_unique(array_column(array_filter($withoutEvents, static fn (array $cells): bool => $cells['section'] === 'Income'), 'amount'))));
        $classes = array_values(array_filter($withoutEvents, static fn (array $cells): bool => $cells['section'] === 'Classes'));
        $this->assertNotSame([], $classes);
        $this->assertSame([null], array_values(array_unique(array_column($classes, 'classes'))));
        $this->assertContains(0, array_column(array_filter($withoutPayments, static fn (array $cells): bool => $cells['section'] === 'Classes'), 'classes'));
    }

    #[Group('slow')]
    public function test_a_reader_without_the_events_and_money_permissions_is_told_no_course_and_no_account(): void
    {
        $this->settings->set(ClassDemandSettings::CLASSES, 1);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $course = $this->demandCourse();
        $this->filledClass($course, 24, 1);
        $this->travel(30)->hours();
        $this->ledgerRows->pay($this->ledgerRows->invoice($this->people->person(), [2500], InvoiceLineType::Donation, forId: $this->unknownId()->value));
        $today = $this->app->make(MembershipDays::class)->today();
        $period = ['from' => $today, 'to' => $today];
        // A role's level of an area gives its lists together; a key is given each permission apart.
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView]);
        [, $with] = $this->signedIn(self::READER);

        $told = $this->lines($this->runBoard($period, $without));
        $shown = $this->lines($this->runBoard($period, $with));

        $this->assertSame(['Total'], array_keys($told['Income'] ?? []), 'Only the fixed line is given, its figures empty.');
        $this->assertSame([], array_filter(array_keys($told['Classes']), static fn (string $line): bool => str_starts_with($line, BoardSummaryReport::NOT_MEETING_DEMAND)));
        $this->assertArrayHasKey('Events held', $told['Classes']);
        $this->assertNotSame(['Total'], array_keys($shown['Income']));
        $this->assertArrayHasKey(BoardSummaryReport::NOT_MEETING_DEMAND.$course->name, $shown['Classes']);
    }

    public function test_a_steward_kept_to_one_area_is_refused(): void
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $this->ground->area('Area '.$this->unknownId()->value)->id)));
        $today = $this->app->make(MembershipDays::class)->today();

        $this->callOperation('POST', '/api/v1/reports/boardSummary/runs', ['from' => $today, 'to' => $today], $headers)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.list');
    }

    /**
     * A membership of a new person on a plan, with one paid span from and to days counted from today.
     *
     * @param  Plan  $plan  The plan.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function paidFrom(Plan $plan, int $from, int $through): void
    {
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($this->people->person(), $plan));
        $this->assertNotInstanceOf(Refusal::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));
    }

    /**
     * A case of a donation a new payer with no saved method owes, opened now, as the follow-up of a failed
     * charge opens one.
     *
     * @param  int  $amount  The donation, in minor units.
     */
    private function openCase(int $amount): void
    {
        $invoice = $this->ledgerRows->invoice($this->people->person(), [$amount], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $ledger = $this->app->make(LedgerReader::class);
        $lines = $ledger->linesOf($invoice);
        $opening = new RecoveryOpening($lines[0]->type, $lines[0]->for_record, $ledger->view($invoice)->payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), RecoveryCause::NoSavedMethod, null);
        $this->assertIsString(DB::transaction(fn (): string|Refusal => $this->app->make(RecoveryCases::class)->open($opening)));
    }

    /**
     * Run the board summary, worked by its job as a worker would, and read it once it is done.
     *
     * @param  array{from: string, to: string}  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runBoard(array $days, array $headers): TestResponse
    {
        $started = $this->callOperation('POST', '/api/v1/reports/boardSummary/runs', $days, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($started);
        $this->assertSame('waiting', $started->json('state'), 'It is heavy.');
        $runId = (string) $started->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertSame('done', $read->json('state'));
        $this->assertSame([null], array_values(array_unique(array_column((array) $read->json('result.rows'), 'personId'))), 'Its rows name nobody.');

        return $read;
    }

    /**
     * Run a light report for a period, done in the call.
     *
     * @param  string  $key  The report.
     * @param  array{from: string, to: string}  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return list<array<string, mixed>> Each row's cells, by column.
     */
    private function rowsOf(string $key, array $days, array $headers): array
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $days, $headers)->assertStatus(202);
        $this->assertSame('done', $response->json('state'));

        return $this->cellsOf($response);
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function cellsOf(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }

    /**
     * The board summary's figures, by section, then line, each for the period and then the period before.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return array<string, array<string, array{0: mixed, 1: mixed}>>
     */
    private function lines(TestResponse $response): array
    {
        $given = [];
        foreach ($this->cellsOf($response) as $cells) {
            $figure = $cells['members'] ?? $cells['classes'] ?? $cells['cases'] ?? $cells['amount'] ?? $cells['recoveryAmount'] ?? $cells['classesWaiting'] ?? null;
            $given[(string) $cells['section']][(string) $cells['line']][(string) $cells['period']] = $figure;
        }
        $lines = [];
        foreach ($given as $section => $ofSection) {
            foreach ($ofSection as $line => $figures) {
                $this->assertSame([BoardSummaryReport::THIS_PERIOD, BoardSummaryReport::PERIOD_BEFORE], array_keys($figures), "{$section}: {$line} is given for both periods, in that order.");
                $lines[$section][$line] = [$figures[BoardSummaryReport::THIS_PERIOD] ?? null, $figures[BoardSummaryReport::PERIOD_BEFORE] ?? null];
            }
        }

        return $lines;
    }

    /**
     * The income by type of a period, each account's net with its months added together.
     *
     * @param  array{from: string, to: string}  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return array<string, int>
     */
    private function incomeOf(array $days, array $headers): array
    {
        $nets = [];
        foreach ($this->rowsOf('incomeByType', $days, $headers) as $cells) {
            $nets[(string) $cells['account']] = ($nets[(string) $cells['account']] ?? 0) + (int) $cells['net'];
        }

        return $nets;
    }

    /**
     * The recovery results' row of all causes for a period.
     *
     * @param  array{from: string, to: string}  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return array<string, mixed>
     */
    private function allCauses(array $days, array $headers): array
    {
        $rows = $this->rowsOf('recoveryResults', $days, $headers);

        return $rows[count($rows) - 1];
    }

    /**
     * What the event activity of a period counts, as the board's lines name it.
     *
     * @param  array{from: string, to: string}  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return array<string, int>
     */
    private function activityOf(array $days, array $headers): array
    {
        $figures = ['Events held' => 0, 'Events canceled' => 0, 'Registrations' => 0, 'Checked in' => 0, 'No-shows' => 0];
        foreach ($this->rowsOf('eventActivity', $days, $headers) as $cells) {
            $figures[$cells['status'] === 'canceled' ? 'Events canceled' : 'Events held']++;
            $figures['Registrations'] += (int) $cells['registrations'];
            $figures['Checked in'] += (int) $cells['checkedIn'];
            $figures['No-shows'] += (int) $cells['noShows'];
        }

        return $figures;
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it: running
     * reports reads personal data, so the admin may export it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * Move the clock to the tenth of a month years ago, at noon, in a month no other test of the class
     * started in, so the days a test reads hold only what it wrote.
     *
     * @return string The day it is then, `Y-m-d`.
     */
    private function startAfresh(): string
    {
        do {
            $moment = CarbonImmutable::now()->subDays(random_int(3650, 9000))->setDay(10)->setTime(12, 0);
        } while (in_array($moment->format('Y-m'), self::$months, true));
        self::$months[] = $moment->format('Y-m');
        $this->travelTo($moment);

        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * A day some days after another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on.
     */
    private function after(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->format('Y-m-d');
    }
}
