<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * readDisputeNeighbors (docs/design.md ADM-1, PAY-11, R129, SEC-10, SEC-28): a dispute's place in the list of
 * disputes under the list's own filter, the newest first. The disputes on either side are those beside it on
 * the list's own pages, each named by what the list's row shows of it, its payer's name and the amount its
 * newest report named; every type of caller the list answers steps through it, across a page; a dispute the
 * filter keeps out holds its place; every caller the list refuses is refused in the same words and counted the
 * same, the path's dispute refused as reading it refuses it; and the call takes the list's filter and nothing
 * else.
 */
final class ReadDisputeNeighborsTest extends PayerListNeighborsTestCase
{
    public function test_the_disputes_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = [$this->dispute(1800), $this->dispute(null), $this->dispute(2500)];
        [, $as] = $this->signedIn([Permission::MoneyDisputeView, ...self::EVERY_PAYER]);

        $walked = $this->assertStepsAsListed('/api/v1/disputes', $this->path(...), $as, $this->ids($made), 'a viewer');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), 'The newest first.');
        $listed = (array) $this->callOperation('GET', '/api/v1/disputes?limit=3', headers: $as)->assertStatus(200)->json('items');
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([((array) $listed[0])['payer']['name'].', $25.00', ((array) $listed[2])['payer']['name'].', $18.00'], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its payer\'s name and the amount its newest report named, as the list\'s row shows them.');
        $middle = $this->callOperation('GET', $this->path($made[2]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame(((array) $listed[1])['payer']['name'], $middle->json('next.name'), 'A dispute no report named an amount of is named by its payer alone.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_disputes_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $made = [$this->dispute(100), $this->dispute(200), $this->dispute(300)];

        foreach ($this->callersOfTheList(Permission::MoneyDisputeView, Permission::MoneyDisputeEdit) as $who => $headers) {
            $walked = $this->assertStepsAsListed('/api/v1/disputes', $this->path(...), $headers, $this->ids($made), $who);
            $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), "{$who} steps through the disputes the list gives them, across a page.");
        }
    }

    public function test_a_dispute_the_filter_keeps_out_holds_its_place(): void
    {
        $first = $this->dispute(100);
        $won = $this->dispute(200, PaymentDisputeState::Won);
        $last = $this->dispute(300);
        [, $as] = $this->signedIn([Permission::MoneyDisputeView, ...self::EVERY_PAYER]);
        $query = '?open=true';

        $walked = $this->assertStepsAsListed('/api/v1/disputes'.$query, fn (string $id): string => $this->path($id).$query, $as, [$last->public_id, $first->public_id], 'the open disputes');
        $left = $this->callOperation('GET', $this->path($won->public_id).$query, headers: $as)->assertStatus(200);

        $this->assertNotContains($won->public_id, $walked);
        $this->assertSame([$last->public_id, $first->public_id, false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A dispute decided keeps its place among the open ones.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $dispute = $this->dispute(500, payer: $family['payer']);
        $callers = $this->callersTheListRefuses(Permission::MoneyDisputeView, $family['payer'], $family['adult']);

        $record = '/api/v1/disputes/'.$dispute->public_id;
        $this->assertAnsweredAsTheList('/api/v1/disputes', $this->path($dispute->public_id), $record, $callers);
        $this->assertAnsweredAsTheList('/api/v1/disputes?open=true', $this->path($dispute->public_id).'?open=true', $record, $callers);
        $this->callOperation('GET', $this->path($dispute->public_id), headers: $callers['an adult of the payer\'s household'])->assertStatus(403)->assertJsonPath('error.permission', 'money.dispute.view');
        $this->callOperation('GET', $this->path($dispute->public_id), headers: $callers['an admin who holds the list and not every payer\'s money'])->assertStatus(403)->assertJsonPath('error.permission', 'money.account.view');
        $this->callOperation('GET', $this->path($dispute->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_payer_who_sees_their_own_money_and_not_everyones_is_refused_as_the_list_refuses_them(): void
    {
        $payer = $this->people->person();
        $mine = $this->dispute(500, payer: $payer);

        $this->assertOnePayersSightIsRefusedAsTheListRefusesIt(Permission::MoneyDisputeView, $payer, '/api/v1/disputes', $this->path($mine->public_id));
    }

    public function test_the_paths_dispute_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $dispute = $this->dispute(100);
        foreach (['no names' => [Permission::MoneyDisputeView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyDisputeView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($dispute->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the dispute refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_unknown_dispute_is_not_found_and_the_read_takes_the_lists_filter_alone(): void
    {
        $dispute = $this->dispute(100);
        [, $as] = $this->signedIn([Permission::MoneyDisputeView, ...self::EVERY_PAYER]);

        $this->assertTakesOnlyTheListsFilters($this->path($dispute->public_id), $this->path($this->unknownId()->value), ['open' => 'yes'], $as);
    }

    /**
     * The read's path for a dispute.
     *
     * @param  string  $id  The dispute's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/disputes/'.$id.'/neighbors';
    }

    /**
     * A dispute of a payment a fake plugin took, as its company reported it.
     *
     * @param  ?int  $amount  The amount the report named, in minor units; null where it named none.
     * @param  PaymentDisputeState  $status  Where it stands.
     * @param  ?Person  $payer  Who paid; a payer of its own where null.
     */
    private function dispute(?int $amount, PaymentDisputeState $status = PaymentDisputeState::Opened, ?Person $payer = null): Dispute
    {
        $plugin = $this->fakePlugin();
        $payer ??= $this->people->person(name: 'Dispute Payer');
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [5000]));
        $this->work();
        $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $reference = 'fake-dp-'.bin2hex(random_bytes(6));
        $this->report($plugin, new PaymentReport(PaymentReportType::Dispute, $reference, new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $charge->refresh()->company_reference, amount: $amount === null ? null : new Money($amount, self::CURRENCY), disputeStatus: $status));

        return $this->stored(Dispute::class)->where('company_reference', $reference)->sole();
    }

    /**
     * The ids of some disputes.
     *
     * @param  list<Dispute>  $disputes  The disputes.
     * @return list<string>
     */
    private function ids(array $disputes): array
    {
        return array_map(static fn (Dispute $dispute): string => $dispute->public_id, $disputes);
    }
}
