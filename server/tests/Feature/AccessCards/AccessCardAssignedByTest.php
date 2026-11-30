<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\People\PersonMerger;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\AccessCards\AssignedByColumn;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * Who assigned an access card (docs/design.md ACC-18, MEM-22): assigning keeps the caller, and a card
 * answers `assignedBy`, null for a card assigned before it was kept and named to every reader of the card; a merge names the person kept; while the column is pending a card is assigned as before
 * and names nobody.
 */
final class AccessCardAssignedByTest extends AccessCardsTestCase
{
    public function test_assigning_keeps_the_caller_and_the_card_names_them_to_every_reader_of_it(): void
    {
        $admin = $this->cardAdmin();
        $member = $this->callers->signedIn();
        $person = $member['person'];

        $assigned = $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber()], $admin['headers'])->assertStatus(201);

        $assigned->assertJsonPath('assignedBy.id', $admin['person']->public_id);
        $this->assertSame($admin['person']->id, $this->stored(AccessCard::class)->where('public_id', $assigned->json('id'))->sole()->assigned_by_person_id);
        $this->callOperation('GET', $this->cardsOf($person), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.assignedBy.id', $admin['person']->public_id);
        $own = $this->callOperation('GET', $this->cardsOf($person), headers: $member['headers'])->assertStatus(200);
        $this->assertSame($assigned->json('id'), $own->json('items.0.id'));
        $this->assertSame($admin['person']->public_id, $own->json('items.0.assignedBy.id'), 'Who assigned it is named to the card\'s own holder too.');
    }

    public function test_a_card_assigned_with_nobody_kept_names_nobody(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $this->cardOf($person);

        $this->callOperation('GET', $this->cardsOf($person), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.assignedBy', null);
    }

    public function test_a_merge_names_the_person_kept_as_the_assigner(): void
    {
        $assigner = $this->people->person();
        $kept = $this->people->person();
        $card = $this->cardOf($this->people->person(), assignedBy: $assigner);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $assigner));

        $this->assertSame($kept->id, $this->stored(AccessCard::class)->whereKey($card->id)->sole()->assigned_by_person_id);
    }

    public function test_while_the_column_is_pending_a_card_is_assigned_as_before_and_names_nobody(): void
    {
        $person = $this->people->person();
        $assigner = $this->people->person();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE access_cards DROP COLUMN assigned_by_person_id');
            });
            $this->app->instance(AssignedByColumn::class, new AssignedByColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(AccessCards::class);

            $card = $this->cardOf($person, assignedBy: $assigner);

            $this->assertNull($this->app->make(AccessCards::class)->assignerOf($card));
        } finally {
            DB::rollBack();
        }
    }
}
