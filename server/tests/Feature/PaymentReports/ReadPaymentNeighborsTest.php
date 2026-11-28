<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Support\Ledger\LedgerReferences;

/**
 * readPaymentNeighbors (docs/design.md ADM-1, PAY-5, R129, SEC-10, SEC-28): a payment's place in the list of
 * payments under the list's own filter, the newest first. The payments on either side are those beside it on
 * the list's own pages, each named by its short reference as the list's row names it; every type of caller the
 * list answers steps through it; a payment kept out by the filter holds its place, and a payer not on file
 * keeps nothing; every caller the list refuses is refused in the same words and counted the same, the path's
 * payment refused as reading it refuses it; and the call takes the list's filter and nothing else.
 */
final class ReadPaymentNeighborsTest extends PayerListNeighborsTestCase
{
    public function test_the_payments_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = $this->madePayments(4);
        [, $as] = $this->signedIn([Permission::MoneyPaymentView, ...self::EVERY_PAYER]);

        $walked = $this->assertStepsAsListed('/api/v1/payments', $this->path(...), $as, $this->ids($made), 'a viewer');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 4), 'The newest first.');
        $placed = $this->callOperation('GET', $this->path($made[2]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([LedgerReferences::of($made[3]->public_id), LedgerReferences::of($made[1]->public_id)], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its short reference, as the list\'s row names it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_payments_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $made = $this->madePayments(3);
        $payer = $this->madePayer();
        $theirs = [$this->paymentOf($payer, 500), $this->paymentOf($payer, 700), $this->paymentOf($payer, 900)];
        $query = '?personId='.$payer->public_id;

        foreach ($this->callersOfTheList(Permission::MoneyPaymentView, Permission::MoneyPaymentEdit) as $who => $headers) {
            $this->assertStepsAsListed('/api/v1/payments', $this->path(...), $headers, $this->ids([...$made, ...$theirs]), $who);
            $walked = $this->assertStepsAsListed('/api/v1/payments'.$query, fn (string $id): string => $this->path($id).$query, $headers, $this->ids($theirs), "{$who}, one payer's");
            $this->assertSame(array_reverse($this->ids($theirs)), $walked, "{$who} steps through the one payer's payments alone.");
        }
    }

    public function test_a_payment_the_filter_keeps_out_holds_its_place_and_a_payer_not_on_file_keeps_nothing(): void
    {
        $payer = $this->madePayer();
        $theirs = [$this->paymentOf($payer, 500), $this->paymentOf($payer, 700)];
        $other = $this->madePayments(1)[0];
        [, $as] = $this->signedIn([Permission::MoneyPaymentView, ...self::EVERY_PAYER]);

        $outside = $this->callOperation('GET', $this->path($other->public_id).'?personId='.$payer->public_id, headers: $as)->assertStatus(200);
        $nobody = $this->callOperation('GET', $this->path($theirs[0]->public_id).'?personId='.$this->unknownId()->value, headers: $as)->assertStatus(200);

        $this->assertSame([null, $theirs[1]->public_id, false, null, 2], [$outside->json('previous'), $outside->json('next.id'), $outside->json('inList'), $outside->json('place'), $outside->json('totalSize')], 'A newer payment of another payer stands before the payer\'s newest.');
        $this->assertSame([null, null, false, 0], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('inList'), $nobody->json('totalSize')]);
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $payment = $this->paymentOf($family['payer'], 2500);
        $callers = $this->callersTheListRefuses(Permission::MoneyPaymentView, $family['payer'], $family['adult']);

        $record = '/api/v1/payments/'.$payment->public_id;
        $this->assertAnsweredAsTheList('/api/v1/payments', $this->path($payment->public_id), $record, $callers);
        $this->assertAnsweredAsTheList('/api/v1/payments?personId='.$family['payer']->public_id, $this->path($payment->public_id).'?personId='.$family['payer']->public_id, $record, $callers);
        $this->callOperation('GET', $this->path($payment->public_id), headers: $callers['the payer themselves'])->assertStatus(403)->assertJsonPath('error.permission', 'money.payment.view');
        $this->callOperation('GET', $this->path($payment->public_id), headers: $callers['an admin who holds the list and not every payer\'s money'])->assertStatus(403)->assertJsonPath('error.permission', 'money.account.view');
        $this->callOperation('GET', $this->path($payment->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_paths_payment_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $payment = $this->madePayments(1)[0];
        foreach (['no names' => [Permission::MoneyPaymentView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyPaymentView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($payment->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the payment refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_unknown_payment_is_not_found_and_the_read_takes_the_lists_filter_alone(): void
    {
        $payment = $this->madePayments(1)[0];
        [, $as] = $this->signedIn([Permission::MoneyPaymentView, ...self::EVERY_PAYER]);

        $this->assertTakesOnlyTheListsFilters($this->path($payment->public_id), $this->path($this->unknownId()->value), ['personId' => 'not-an-id'], $as);
    }

    /**
     * The read's path for a payment.
     *
     * @param  string  $id  The payment's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/payments/'.$id.'/neighbors';
    }

    /**
     * Payments of payers of their own, made one after another, so the last is the newest.
     *
     * @param  int  $count  How many.
     * @return list<Payment> The oldest first.
     */
    private function madePayments(int $count): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $made[] = $this->paymentOf($this->madePayer(), 1000 + $i);
        }

        return $made;
    }

    /**
     * A payer of their own.
     */
    private function madePayer(): Person
    {
        return $this->people->person();
    }

    /**
     * A payment of a payer's invoice of one line, paid in full.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  The line's price, in minor units.
     */
    private function paymentOf(Person $payer, int $amount): Payment
    {
        return $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [$amount]));
    }

    /**
     * The ids of some payments.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return list<string>
     */
    private function ids(array $payments): array
    {
        return array_map(static fn (Payment $payment): string => $payment->public_id, $payments);
    }
}
