<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Models\AccessCards\AccessCard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The access cards part's table obeys the audit path (docs/design.md AUD-1, AUD-9, R51, D154): the card
 * model declares every column's audit class and its reference, and its table has no default and no
 * foreign key that acts. The database by itself refuses a second card of one number not unassigned, so
 * the rule holds for a write that goes round the service's lock.
 */
final class AccessCardsCensusTest extends AccessCardsTestCase
{
    public function test_the_card_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(AccessCard::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AccessCard::class]));
    }

    public function test_the_database_refuses_one_number_twice_among_cards_not_unassigned_without_the_lock(): void
    {
        $card = $this->cardOf($this->people->person());
        $other = $this->people->person();
        $copy = fn (?\DateTimeImmutable $unassignedAt): AccessCard => new AccessCard(['person_id' => $other->id, 'name' => 'Sample card', 'number_digest' => $card->number_digest, 'encrypted_number' => $card->encrypted_number, 'unassigned_at' => $unassignedAt]);

        $unassigned = DB::transaction(static fn (): bool => $copy(now()->addMinute()->toDateTimeImmutable())->save());
        $this->assertTrue($unassigned, 'A card unassigned may share the number.');
        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(static fn (): bool => $copy(null)->save());
    }

    public function test_the_cards_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('access_cards', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['access_cards']));
    }
}
