<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Models\AccessCards\AccessCard;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The access cards part's table obeys the audit path (docs/design.md AUD-1, AUD-9, R51, D154): the card
 * model declares every column's audit class and its reference, and its table has no default and no
 * foreign key that acts.
 */
final class AccessCardsCensusTest extends AccessCardsTestCase
{
    public function test_the_card_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(AccessCard::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AccessCard::class]));
    }

    public function test_the_cards_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('access_cards', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['access_cards']));
    }
}
