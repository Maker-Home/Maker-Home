<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\People\PersonMerger;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The hardware's record passes the audit census (docs/design.md AUD-9, R51): every column declared, a
 * set-up code's fingerprint a secret, no default and no foreign key that acts; and a merge moves who
 * added a piece and who set it up to the person kept, through the audit path (MEM-14).
 */
final class HardwareCensusTest extends HardwareTestCase
{
    public function test_the_hardware_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(Hardware::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Hardware::class]));
        $this->assertSame([], AuditedModelCensus::findings([IntegrationKey::class]));
    }

    public function test_the_hardware_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('hardware', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['hardware', 'integration_keys']));
    }

    public function test_a_merge_moves_who_added_a_piece_and_who_set_it_up_to_the_person_kept(): void
    {
        $merged = $this->manager();
        $kept = $this->app->make(PersonFixture::class)->person();
        $reader = $this->addReader($merged['headers']);
        $this->callOperation('POST', '/api/v1/hardware/'.$reader['id'].'/setUps', headers: $merged['headers'])->assertStatus(201);
        $before = $this->hardwareEntries($reader['id'], 'updated');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged['person'], $merged['person']));

        $row = DB::table('hardware')->where('public_id', $reader['id'])->first(['added_by_person_id', 'set_up_by_person_id']);
        $this->assertNotNull($row);
        $this->assertSame([$kept->id, $kept->id], [(int) $row->added_by_person_id, (int) $row->set_up_by_person_id]);
        $this->assertSame($before + 1, $this->hardwareEntries($reader['id'], 'updated'), 'The move is written through the audit path.');
    }
}
