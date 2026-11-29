<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryReader;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * readRecoveryCaseNeighbors (docs/design.md ADM-1, PAY-35, R129, SEC-10, SEC-28): a case's place in the list of
 * cases of failed payments across people under the list's own filters, the oldest first. The cases on either
 * side are those beside it on the list's own pages, each named by what the list's row shows of it, its payer's
 * name and what is affected; every type of caller the list answers steps through it, across a page; a case the
 * filters keep out, by its standing among them, holds its place; every caller the list refuses is refused in the
 * same words and counted the same, the path's case refused as reading it refuses it; and the call takes the
 * list's filters and nothing else.
 */
final class ReadRecoveryCaseNeighborsTest extends PayerListNeighborsTestCase
{
    /** The standings of an open case, as the payments board's Open view asks them. */
    private const string OPEN = 'retrying,waitingOnMember,withAdmins';

    public function test_the_cases_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = [$this->opened(), $this->opened(), $this->opened()];
        [, $as] = $this->signedIn([Permission::MoneyRecoveryCaseView, ...self::EVERY_PAYER]);

        $walked = $this->walkToTheEnd($as, $made, '', 'a viewer');

        $this->assertSame($this->ids($made), array_slice($walked, -3), 'The oldest first.');
        $listed = (array) $this->callOperation('GET', '/api/v1/recoveryCases?limit=100', headers: $as)->assertStatus(200)->json('items');
        $rows = [];
        foreach ($listed as $row) {
            $rows[((array) $row)['id']] = ((array) $row)['payer']['name'].', '.((array) $row)['words'];
        }
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([$rows[$made[0]->public_id], $rows[$made[2]->public_id]], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its payer\'s name and what is affected, as the list\'s row shows them.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_cases_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $made = [$this->opened(), $this->opened(), $this->opened()];

        foreach ($this->callersOfTheList(Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseEdit) as $who => $headers) {
            $walked = $this->walkToTheEnd($headers, $made, '', $who);
            $this->assertSame($this->ids($made), array_slice($walked, -3), "{$who} steps through the cases the list gives them, across a page.");
        }
    }

    public function test_a_case_the_filters_keep_out_holds_its_place(): void
    {
        $first = $this->opened();
        $closed = $this->opened();
        $last = $this->opened();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(RecoveryClosures::class)->close($closed, ActedBy::person($this->people->person()), 'Paid in person.')));
        [, $as] = $this->signedIn([Permission::MoneyRecoveryCaseView, ...self::EVERY_PAYER]);
        $query = '?standing='.self::OPEN.'&type=itemTerm&contacted=false';

        $walked = $this->walkToTheEnd($as, [$first, $last], $query, 'the open cases');
        $left = $this->callOperation('GET', $this->path($closed->public_id).$query, headers: $as)->assertStatus(200);

        $this->assertNotContains($closed->public_id, $walked);
        $this->assertSame([$first->public_id, $last->public_id, false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A closed case keeps its place among the open ones.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $case = $this->opened($family['payer']);
        $callers = $this->callersTheListRefuses(Permission::MoneyRecoveryCaseView, $family['payer'], $family['adult']);

        $record = '/api/v1/recoveryCases/'.$case->public_id;
        $this->assertAnsweredAsTheList('/api/v1/recoveryCases', $this->path($case->public_id), $record, $callers);
        $this->assertAnsweredAsTheList('/api/v1/recoveryCases?standing='.self::OPEN, $this->path($case->public_id).'?standing='.self::OPEN, $record, $callers);
        $this->callOperation('GET', $this->path($case->public_id), headers: $callers['an adult of the payer\'s household'])->assertStatus(403)->assertJsonPath('error.permission', 'money.recoveryCase.view');
        $this->callOperation('GET', $this->path($case->public_id), headers: $callers['an admin who holds the list and not every payer\'s money'])->assertStatus(403)->assertJsonPath('error.permission', 'money.account.view');
        $this->callOperation('GET', $this->path($case->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_payer_who_sees_their_own_money_and_not_everyones_is_refused_as_the_list_refuses_them(): void
    {
        $payer = $this->people->person();
        $mine = $this->opened($payer);

        $this->assertOnePayersSightIsRefusedAsTheListRefusesIt(Permission::MoneyRecoveryCaseView, $payer, '/api/v1/recoveryCases', $this->path($mine->public_id));
    }

    public function test_the_paths_case_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $case = $this->opened();
        foreach (['no names' => [Permission::MoneyRecoveryCaseView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyRecoveryCaseView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($case->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the case refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_unknown_case_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        $case = $this->opened();
        [, $as] = $this->signedIn([Permission::MoneyRecoveryCaseView, ...self::EVERY_PAYER]);

        $this->assertTakesOnlyTheListsFilters($this->path($case->public_id), $this->path($this->unknownId()->value), ['standing' => 'open', 'held' => 'yes', 'from' => 'today'], $as);
    }

    /**
     * Walk the whole list, the oldest first, so the cases made last stand at its end, and hold each case given
     * to its place, as {@see assertStepsAsListed()} holds it.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<RecoveryCase>  $cases  The cases.
     * @param  string  $query  The list's filters from `?`, or nothing.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function walkToTheEnd(array $headers, array $cases, string $query, string $case): array
    {
        $joiner = $query === '' ? '?' : '&';
        // The list is walked whole: no id of the walk is left out, so it stops only at the list's end.
        $walked = (array) $this->callOperation('GET', '/api/v1/recoveryCases'.$query.$joiner.'limit=100', headers: $headers)->assertStatus(200)->json('items');
        $every = array_map(static fn (mixed $row): string => (string) ((array) $row)['id'], $walked);

        return $this->assertStepsAsListed('/api/v1/recoveryCases'.$query, fn (string $id): string => $this->path($id).$query, $headers, [...array_values(array_diff($every, $this->ids($cases))), ...$this->ids($cases)], $case);
    }

    /**
     * The read's path for a case.
     *
     * @param  string  $id  The case's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/recoveryCases/'.$id.'/neighbors';
    }

    /**
     * A case opened for a payer with no saved payment method, as the follow-up of an invoice that could not be
     * charged opens one, for the invoice's one line of a service.
     *
     * @param  ?Person  $payer  Who pays; a payer of their own where null.
     */
    private function opened(?Person $payer = null): RecoveryCase
    {
        $payer ??= $this->people->person(name: 'Case Payer');
        $invoice = $this->ledgerRows->invoice($payer, [2500], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $opening = new RecoveryOpening($lines[0]->type, $lines[0]->for_record, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), RecoveryCause::NoSavedMethod, null);
        $caseId = DB::transaction(fn (): mixed => $this->app->make(RecoveryCases::class)->open($opening));
        $this->assertIsString($caseId);
        $case = $this->app->make(RecoveryReader::class)->find($caseId);
        $this->assertInstanceOf(RecoveryCase::class, $case);

        return $case;
    }

    /**
     * The ids of some cases.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return list<string>
     */
    private function ids(array $cases): array
    {
        return array_map(static fn (RecoveryCase $case): string => $case->public_id, $cases);
    }
}
