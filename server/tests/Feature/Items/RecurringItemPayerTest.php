<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Support\Ledger\DueItem;

/**
 * The person a recurring item is billed to reads it and ends it (docs/design.md SVC-8, PRM-15, SEC-10):
 * a household's payer takes a tote for one of its adults, the adult is then taken out of the household,
 * and the payer, still billed for it, reads it, finds it in their own list and ends it, so it is raised no
 * more; anyone else is answered as for a recurring item that does not exist. The payer reaches nothing
 * else of the adult by it: not their record, not their own list, not a recurring item they pay for.
 */
final class RecurringItemPayerTest extends RecurringItemsTestCase
{
    public function test_the_payer_of_a_tote_taken_for_someone_who_left_the_household_reads_lists_and_ends_it(): void
    {
        $family = $this->fixture->family();
        $payer = $family['payer'];
        $adult = $family['adult'];
        $this->savedFake($payer, $this->plugin);
        $holding = $this->holdings->taken($adult, $this->items->term($this->items->item(monthly: 3000, numbered: false), ItemPriceTerm::Monthly), $payer)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->work();
        $this->assertSame($payer->id, $holding->payer_person_id);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->remove($family['household'], $adult));
        $stored = $this->stored(Person::class)->whereKey($adult->id)->sole();
        $this->assertNull($this->app->make(HouseholdRepository::class)->findForPerson($stored), 'The adult has left the household.');
        $next = $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $this->assertNotNull($next);
        $this->assertSame([$holding->public_id], $this->dueFor($payer, $next), 'The payer is still billed for it.');

        [, $asPayer] = $this->signedIn(person: $payer);
        $path = '/api/v1/recurringItems/'.$holding->public_id;
        $this->callOperation('GET', $path, headers: $asPayer)->assertStatus(200)
            ->assertJsonPath('id', $holding->public_id)->assertJsonPath('holder.id', $adult->public_id)->assertJsonPath('payer.id', $payer->public_id)->assertJsonPath('state', 'active');
        $list = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recurringItems', headers: $asPayer)->assertStatus(200);
        $this->assertContains($holding->public_id, array_column((array) $list->json('items'), 'id'), 'It stands in the payer\'s own list.');
        $ownItem = $this->holdings->brought($adult, $this->items->term($this->items->item(monthly: 700, numbered: false), ItemPriceTerm::Monthly), null);
        $this->assertSame($adult->id, $ownItem->payer_person_id, 'The adult pays for this one themselves.');
        $this->assertNotContains($ownItem->public_id, array_column((array) $list->json('items'), 'id'));
        $unknownPerson = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value, headers: $asPayer)->assertStatus(403)->getContent();
        $this->assertSame($unknownPerson, $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(403)->getContent(), 'The payer is not given the holder\'s own record.');
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/recurringItems', headers: $asPayer)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$ownItem->public_id, headers: $asPayer)->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$ownItem->public_id.'/end', null, $asPayer)->assertStatus(403);
        $this->assertNull($this->stored(RecurringItem::class)->whereKey($ownItem->id)->sole()->ending_asked_at);

        [, $asOther] = $this->signedIn();
        $refused = $this->callOperation('GET', $path, headers: $asOther)->assertStatus(403)->getContent();
        $this->assertSame($refused, $this->callOperation('GET', '/api/v1/recurringItems/'.$this->unknownId()->value, headers: $asOther)->assertStatus(403)->getContent());
        $this->callOperationFromRead('POST', $path.'/end', null, $asOther)->assertStatus(403);
        $this->assertNull($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->ending_asked_at, 'Nobody else ends it.');

        $this->callOperationFromRead('POST', $path.'/end', null, $asPayer)->assertStatus(200)->assertJsonPath('id', $holding->public_id);
        $this->assertNotNull($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->ending_asked_at);
        $this->assertSame([], $this->dueFor($payer, $next), 'Ended, it is charged no more.');
    }

    /**
     * The recurring items raised for a payer on a day, by their public ids.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<string>
     */
    private function dueFor(Person $payer, string $day): array
    {
        return array_map(static fn (DueItem $item): string => $item->forId, $this->app->make(RecurringItemDues::class)->itemsDue($payer->public_id, $day, MembershipBiller::Here));
    }
}
