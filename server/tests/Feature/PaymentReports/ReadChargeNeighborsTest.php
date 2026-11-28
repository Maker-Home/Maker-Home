<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Support\Integrations\InstalledPlugin;

/**
 * readChargeNeighbors (docs/design.md ADM-1, PAY-16, R129, SEC-10, SEC-28): a charge's place in the list of
 * charges under the list's own filters, the newest first. The charges on either side are those beside it on
 * the list's own pages, each named by what the list's row shows of it, its payer's name and its amount; every
 * type of caller the list answers steps through it; a charge the filters keep out holds its place; every
 * caller the list refuses is refused in the same words and counted the same, the path's charge refused as
 * reading it refuses it; and the call takes the list's filters and nothing else.
 */
final class ReadChargeNeighborsTest extends PayerListNeighborsTestCase
{
    public function test_the_charges_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $plugin = $this->fakePlugin();
        $made = [$this->chargeOf($this->people->person(), $plugin, 1000), $this->chargeOf($this->people->person(), $plugin, 2000), $this->chargeOf($this->people->person(), $plugin, 3050)];
        [, $as] = $this->signedIn([Permission::MoneyChargeView, ...self::EVERY_PAYER]);

        $walked = $this->assertStepsAsListed('/api/v1/charges', $this->path(...), $as, $this->ids($made), 'a viewer');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), 'The newest first.');
        $rows = array_column((array) $this->callOperation('GET', '/api/v1/charges?limit=3', headers: $as)->assertStatus(200)->json('items'), null, 'id');
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([$rows[$made[2]->public_id]['payer']['name'].', $30.50', $rows[$made[0]->public_id]['payer']['name'].', $10.00'], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its payer\'s name and its amount, as the list\'s row shows them.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_charges_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $plugin = $this->fakePlugin();
        $made = [$this->chargeOf($this->people->person(), $plugin, 1000), $this->chargeOf($this->people->person(), $plugin, 2000), $this->chargeOf($this->people->person(), $plugin, 3000)];

        foreach ($this->callersOfTheList(Permission::MoneyChargeView, Permission::MoneyChargeSettle) as $who => $headers) {
            $walked = $this->assertStepsAsListed('/api/v1/charges', $this->path(...), $headers, $this->ids($made), $who);
            $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), "{$who} steps through the charges the list gives them.");
        }
    }

    public function test_a_charge_the_filters_keep_out_holds_its_place(): void
    {
        $plugin = $this->fakePlugin();
        $first = $this->chargeOf($this->people->person(), $plugin, 1000);
        $waiting = $this->chargeOf($this->people->person(), $plugin, 2000, 'pending');
        $last = $this->chargeOf($this->people->person(), $plugin, 3000);
        $this->work();
        [, $as] = $this->signedIn([Permission::MoneyChargeView, ...self::EVERY_PAYER]);
        $query = '?state=succeeded&stuck=false';

        $walked = $this->assertStepsAsListed('/api/v1/charges'.$query, fn (string $id): string => $this->path($id).$query, $as, [$first->public_id, $last->public_id], 'the charges that succeeded');
        $left = $this->callOperation('GET', $this->path($waiting->public_id).$query, headers: $as)->assertStatus(200);

        $this->assertNotContains($waiting->public_id, $walked);
        $this->assertSame([$last->public_id, $first->public_id, false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A charge still pending keeps its place among those that succeeded.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $charge = $this->chargeOf($family['payer'], $this->fakePlugin(), 2500);
        $callers = $this->callersTheListRefuses(Permission::MoneyChargeView, $family['payer'], $family['adult']);

        $record = '/api/v1/charges/'.$charge->public_id;
        $this->assertAnsweredAsTheList('/api/v1/charges', $this->path($charge->public_id), $record, $callers);
        $this->assertAnsweredAsTheList('/api/v1/charges?stuck=true', $this->path($charge->public_id).'?stuck=true', $record, $callers);
        $this->callOperation('GET', $this->path($charge->public_id), headers: $callers['the payer themselves'])->assertStatus(403)->assertJsonPath('error.permission', 'money.charge.view');
        $this->callOperation('GET', $this->path($charge->public_id), headers: $callers['an admin who sees every payer\'s money and not their names'])->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
        $this->callOperation('GET', $this->path($charge->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_paths_charge_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $charge = $this->chargeOf($this->people->person(), $this->fakePlugin(), 1000);
        foreach (['no names' => [Permission::MoneyChargeView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyChargeView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($charge->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the charge refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_unknown_charge_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        $charge = $this->chargeOf($this->people->person(), $this->fakePlugin(), 1000);
        [, $as] = $this->signedIn([Permission::MoneyChargeView, ...self::EVERY_PAYER]);

        $this->assertTakesOnlyTheListsFilters($this->path($charge->public_id), $this->path($this->unknownId()->value), ['state' => 'pending,taken', 'stuck' => '1'], $as);
    }

    /**
     * The read's path for a charge.
     *
     * @param  string  $id  The charge's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/charges/'.$id.'/neighbors';
    }

    /**
     * A charge of a payer's invoice of one line to a saved method of the fake plugin, not yet carried out.
     *
     * @param  Person  $payer  The payer.
     * @param  InstalledPlugin  $plugin  The fake plugin.
     * @param  int  $amount  The line's price, in minor units.
     * @param  string  $word  How the company ends a charge to the method: `succeeded` or `pending`.
     */
    private function chargeOf(Person $payer, InstalledPlugin $plugin, int $amount, string $word = 'succeeded'): Charge
    {
        $this->savedFake($payer, $plugin, $word);

        return $this->payments->charge($this->ledgerRows->invoice($payer, [$amount]));
    }

    /**
     * The ids of some charges.
     *
     * @param  list<Charge>  $charges  The charges.
     * @return list<string>
     */
    private function ids(array $charges): array
    {
        return array_map(static fn (Charge $charge): string => $charge->public_id, $charges);
    }
}
