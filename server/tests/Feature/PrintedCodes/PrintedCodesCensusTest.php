<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Contracts\People\PersonMerger;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The printed codes' record passes the audit census (docs/design.md AUD-9, R51): every column declared,
 * the fingerprint a secret, no default and no foreign key that acts; and a merge moves a person's codes
 * to the person kept, through the audit path, so they then resolve to that person (MEM-14).
 */
final class PrintedCodesCensusTest extends PrintedCodesTestCase
{
    public function test_the_printed_code_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(PrintedCode::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([PrintedCode::class]));
    }

    public function test_the_printed_codes_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('printed_codes', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['printed_codes']));
    }

    public function test_a_merge_moves_a_persons_codes_to_the_person_kept_and_they_then_resolve_to_them(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $working = $this->codes->code($merged);
        $revoked = $this->codes->revoked($merged);
        $own = $this->codes->code($kept);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(3, $this->stored(PrintedCode::class)->where('person_id', $kept->id)->count());
        $this->assertSame(0, $this->stored(PrintedCode::class)->where('person_id', $merged->id)->count());
        $this->assertSame([$kept->public_id, $kept->public_id, null], [$this->holderOf($working->text->text()), $this->holderOf($own->text->text()), $this->holderOf($revoked->text->text())]);
        foreach ([[$working, 1], [$revoked, 2]] as [$moved, $updates]) {
            $this->assertSame($updates, DB::table('audit_entries')->where('record_type', 'printedCode')->where('record_public_id', $moved->code->public_id)->where('action', 'updated')->count(), 'The move is written through the audit path.');
        }
    }
}
