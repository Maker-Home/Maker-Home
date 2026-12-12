<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Models\Access\AccessRecord;
use App\Models\Agreements\AgreementSignature;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Areas\Areas;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\FakeActorContext;

/**
 * The joining funnel (docs/design.md REP-4, MEM-5, MEM-22), run through the engine as a client runs it:
 * of the people first granted a tour's certification of the test's own in the period, those who signed
 * every agreement the areas at the top list, paid by a membership of their own or of their household, were
 * granted the orientation's certification and made an entry, each step a share of the tour; the
 * orientation's cells empty where none is named; one who signed one of two agreements listed not counted
 * at the paperwork; and the same statements for more people as for fewer. Since the certifications are the
 * test's own, the people counted are the test's alone; while a run reads what the areas at the top list,
 * every other area at the top is retired, in a transaction rolled back after it.
 */
final class JoiningFunnelReportTest extends CertificationReportsTestCase
{
    public function test_each_step_counts_the_people_given_the_tour_who_reached_it(): void
    {
        $keeper = $this->keeper();
        $tour = $this->certification($keeper);
        $orientation = $this->certification($keeper);
        $agreement = $this->agreement();
        $area = $this->place();
        $whole = $this->people->person();
        $this->fixture->inGoodStanding(holder: $whole);
        $household = $this->fixture->family()['adult'];
        $nothing = $this->people->person();
        foreach ([$whole, $household, $nothing] as $person) {
            $this->grant($keeper, $person, $tour);
        }
        $this->signed($agreement, $whole);
        $this->signed($agreement, $household);
        $this->entered($whole, $area);
        $this->entered($household, $area, AccessAction::Ask);
        $this->grant($keeper, $this->people->person(), $orientation);
        $reader = $this->reader();
        $period = ['from' => $this->day(), 'to' => $this->day()];

        [$named, $unnamed] = $this->onlyListedAtTheTop(fn (): array => [
            $this->stepsOf($this->runReport('joiningFunnel', [...$period, 'comparePrevious' => true, 'parameters' => ['tourCertificationId' => $tour->public_id, 'orientationCertificationId' => $orientation->public_id]], $reader)),
            $this->stepsOf($this->runReport('joiningFunnel', [...$period, 'parameters' => ['tourCertificationId' => $tour->public_id]], $reader)),
        ], $agreement);

        $this->assertSame([
            'Tour' => [3, 100],
            'Paperwork' => [2, 67],
            'Payment' => [2, 67],
            'Orientation' => [0, 0],
            'First visit' => [1, 33],
        ], $named, 'Paid by their own membership or their household\'s; nobody given the tour was granted the orientation; an ask is no first visit.');
        $this->assertSame([null, null], $unnamed['Orientation'], 'With no orientation named, its row is empty.');
    }

    public function test_the_paperwork_counts_a_person_who_signed_both_agreements_listed_at_the_top_and_not_one_who_signed_one(): void
    {
        $keeper = $this->keeper();
        $tour = $this->certification($keeper);
        $one = $this->agreement();
        $two = $this->agreement();
        $both = $this->people->person();
        $half = $this->people->person();
        foreach ([$both, $half] as $person) {
            $this->grant($keeper, $person, $tour);
            $this->signed($one, $person);
        }
        $this->signed($two, $both);
        $body = ['from' => $this->day(), 'to' => $this->day(), 'parameters' => ['tourCertificationId' => $tour->public_id]];
        $reader = $this->reader();

        $steps = $this->onlyListedAtTheTop(fn (): array => $this->stepsOf($this->runReport('joiningFunnel', $body, $reader)), $one, $two);

        $this->assertSame([[2, 100], [1, 50]], [$steps['Tour'], $steps['Paperwork']]);
    }

    public function test_the_first_visit_is_given_only_to_a_reader_of_the_whole_access_record(): void
    {
        $keeper = $this->keeper();
        $tour = $this->certification($keeper);
        $person = $this->people->person();
        $this->grant($keeper, $person, $tour);
        $this->entered($person, $this->place());
        [, $lister] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $steps = $this->stepsOf($this->runReport('joiningFunnel', ['from' => $this->day(), 'to' => $this->day(), 'parameters' => ['tourCertificationId' => $tour->public_id]], $lister));

        $this->assertSame(['Tour', 'Paperwork', 'Payment', 'Orientation'], array_keys($steps), 'Whether the people given the tour entered is the access record\'s, so its row is not given.');
    }

    public function test_it_reads_the_same_statements_for_more_people(): void
    {
        $keeper = $this->keeper();
        $tour = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(), $tour);
        $definition = $this->app->make(ReportDefinitions::class)->find('joiningFunnel');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $query = new ReportQuery($days->today(), $days->today(), $days->now(), ['tourCertificationId' => $tour->public_id]);
        $definition->rows($query, 10_000);
        $few = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        foreach (range(1, 3) as $more) {
            $person = $this->people->person();
            $this->fixture->inGoodStanding(holder: $person);
            $this->grant($keeper, $person, $tour);
        }

        $this->assertSame($few, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), 'More people take no read of their own.');
    }

    /**
     * A person signed in who runs reports, lists every membership and reads the access record.
     *
     * @return array<string, string>
     */
    private function reader(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView]);

        return $headers;
    }

    /**
     * An agreement of the test's own.
     */
    private function agreement(): Document
    {
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Sample agreement '.bin2hex(random_bytes(3)), 'The first text.'));
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * Do some work while the areas at the top list some agreements of the test's own alone, in order: every
     * other area at the top is retired and one of the test's own lists them, inside a transaction that is
     * rolled back after it.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @param  Document  ...$agreements  The agreements.
     * @return TResult
     */
    private function onlyListedAtTheTop(\Closure $work, Document ...$agreements): mixed
    {
        DB::beginTransaction();
        try {
            // One statement for every area at the top, outside the audit path, and rolled back with the rest.
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('areas')->whereNull('parent_id')->whereNull('retired_at')->update(['retired_at' => now()]));
            $top = $this->app->make(AreaFixture::class)->area('Top');
            $this->app->make(SignedAgreementFixture::class)->requireOn((new Area)->newQuery()->whereKey($top->key)->firstOrFail(), ...$agreements);

            return $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Sign an agreement's current version through the service, now.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Who signs.
     */
    private function signed(Document $agreement, Person $person): void
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id];
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Signed '.$person->display_name, AgreementSigningPlace::Portal)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }

    /**
     * An area of the test's own.
     */
    private function place(): Area
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Area '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * Write one allowed check at an area to the access record, now, as the one decider writes it.
     *
     * @param  Person  $person  Whose credential it was.
     * @param  Area  $area  Where.
     * @param  AccessAction  $action  What the caller was doing: an ask is no visit.
     */
    private function entered(Person $person, Area $area, AccessAction $action = AccessAction::Start): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => (new AccessRecord([
            'action' => $action,
            'person_id' => $person->id,
            'credential_type' => AccessCredentialType::Badge,
            'allowed' => true,
            'reason' => null,
            'checked_at' => now()->utc(),
            'area_id' => $area->id,
            'agreements_not_asked' => false,
        ]))->save()));
    }

    /**
     * A run's people and share at each step, by the step.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function stepsOf(TestResponse $response): array
    {
        $steps = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $this->assertNull($row['personId'], 'A row names nobody.');
            $cells = array_column((array) $row['cells'], 'value', 'column');
            $steps[(string) $cells['step']] = [$cells['people'], $cells['share']];
        }

        return $steps;
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
