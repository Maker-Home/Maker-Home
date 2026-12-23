<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * The base of the agreement reports' tests, on the reports part's base (AGR-9).
 *
 * It gives each test agreements of the test's own, the areas at the top listing those alone while a piece of work runs,
 * signatures given now or at a moment before, and the reports run through the operation and read back by row. Every
 * report reads everyone on file, so a test looks for the rows of the people it made, by their ids.
 */
abstract class AgreementReportsTestCase extends ReportsTestCase
{
    /**
     * An agreement of the test's own, a document that must be signed.
     *
     * @param  ?int  $lifetimeDays  How many whole days a signature counts; null for ever.
     */
    protected function agreement(?int $lifetimeDays = null): Document
    {
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Sample agreement '.bin2hex(random_bytes(3)), 'The first text.', [], $lifetimeDays));
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * Do some work while the areas at the top list some agreements of the test's own alone, in order, or none
     * where none is given, and no agreement is required for anything: every other area at the top is retired
     * and one of the test's own lists them, inside a transaction that is rolled back after it.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @param  Document  ...$agreements  The agreements.
     * @return TResult
     */
    protected function listedAtTheTop(\Closure $work, Document ...$agreements): mixed
    {
        DB::beginTransaction();
        try {
            // One statement for every area at the top, outside the audit path, and rolled back with the rest.
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('areas')->whereNull('parent_id')->whereNull('retired_at')->update(['retired_at' => now()]));
            // Nothing other tests left is required for anything either, as the report reads that too (AGR-4).
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('documents')->update(['signing_holds_memberships_from' => null, 'signing_required_for_events' => false, 'signing_required_for_access' => false]));
            if ($agreements !== []) {
                $top = $this->app->make(AreaFixture::class)->area('Top');
                $this->app->make(SignedAgreementFixture::class)->requireOn((new Area)->newQuery()->whereKey($top->key)->firstOrFail(), ...$agreements);
            }

            return $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Sign an agreement's current version through the service, now or at a moment before.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     * @param  ?\DateTimeImmutable  $at  When it was signed; null for now.
     */
    protected function signed(Document $agreement, Person $person, ?Person $guardian = null, ?\DateTimeImmutable $at = null): AgreementSignature
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id];
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Signed '.$person->display_name, AgreementSigningPlace::Portal, $guardian, $at)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);

        return $signed;
    }

    /**
     * Run a report through the operation, answered as declared and done at once.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The run's body: its day or period and its parameters.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    protected function runReport(string $report, array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows of some people, each its cells by column, in the run's order.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Person>  $people  The people looked for.
     * @return list<array<string, mixed>>
     */
    protected function rowsOf(TestResponse $response, array $people): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            if (in_array($row['personId'], $ids, true)) {
                $rows[] = ['personId' => $row['personId'], ...array_column((array) $row['cells'], 'value', 'column')];
            }
        }

        return $rows;
    }

    /**
     * The ids of the people a run's rows name, each once, sorted.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<string>
     */
    protected function peopleOf(TestResponse $response): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['personId'], (array) $response->json('result.rows'))));
        sort($ids);

        return $ids;
    }

    /**
     * Some people's ids, sorted.
     *
     * @param  list<Person>  $people  The people.
     * @return list<string>
     */
    protected static function idsOf(array $people): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        sort($ids);

        return $ids;
    }

    /**
     * Today as the organization counts it, `Y-m-d`, some days on.
     *
     * @param  int  $offset  How many days on; negative for before.
     */
    protected function day(int $offset = 0): string
    {
        return $this->app->make(MembershipDays::class)->dayOf(now()->addDays($offset));
    }

    /**
     * A moment some whole days before now.
     *
     * @param  int  $days  How many days before.
     */
    protected function daysAgo(int $days): \DateTimeImmutable
    {
        return now()->subDays($days)->toDateTimeImmutable();
    }
}
