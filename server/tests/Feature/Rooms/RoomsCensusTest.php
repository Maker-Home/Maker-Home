<?php

declare(strict_types=1);

namespace Tests\Feature\Rooms;

use App\Models\Rooms\Room;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The rooms part's record passes the audit census (docs/design.md AUD-9, R51): every column has its audit
 * class, no column has a default the database fills, and no foreign key acts.
 */
final class RoomsCensusTest extends RoomsTestCase
{
    public function test_the_room_model_declares_every_column(): void
    {
        $this->assertContains(Room::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Room::class]));
    }

    public function test_the_rooms_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('rooms', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['rooms']));
    }
}
