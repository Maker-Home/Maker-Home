<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\People\PersonMerger;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Hardware\HardwareService;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The hardware's records pass the audit census (docs/design.md AUD-9, R51): a piece's and a release's,
 * every column declared, no default and no foreign key that acts; and a merge moves who added a piece, who
 * ordered its release and who uploaded a release to the person kept, through the audit path (MEM-14).
 */
final class HardwareCensusTest extends HardwareTestCase
{
    public function test_the_hardware_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(Hardware::class, AuditedModelCensus::applicationModels());
        $this->assertContains(HardwareRelease::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Hardware::class, HardwareRelease::class]));
        $this->assertSame([], AuditedModelCensus::findings([IntegrationKey::class]));
    }

    public function test_the_hardware_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('hardware', AuditedModelCensus::recordTables());
        $this->assertContains('hardware_releases', AuditedModelCensus::recordTables());
        $this->assertNotContains('hardware_release_keys', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['hardware', 'hardware_releases', 'integration_keys']));
    }

    public function test_a_merge_moves_who_added_a_piece_to_the_person_kept(): void
    {
        $merged = $this->manager();
        $kept = $this->app->make(PersonFixture::class)->person();
        $reader = $this->addReader($merged['headers']);
        $before = $this->hardwareEntries($reader['id'], 'updated');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged['person'], $merged['person']));

        $row = DB::table('hardware')->where('public_id', $reader['id'])->first(['added_by_person_id']);
        $this->assertNotNull($row);
        $this->assertSame($kept->id, (int) $row->added_by_person_id);
        $this->assertSame($before + 1, $this->hardwareEntries($reader['id'], 'updated'), 'The move is written through the audit path.');
    }

    public function test_a_merge_moves_who_ordered_a_release_and_who_uploaded_it_to_the_person_kept(): void
    {
        $merged = $this->manager();
        $kept = $this->app->make(PersonFixture::class)->person();
        $reader = $this->app->make(HardwareService::class)->find($this->addReader($merged['headers'])['id']);
        $this->assertNotNull($reader);
        $version = '9.'.random_int(1, 999_999_999);
        $release = DB::transaction(static function () use ($merged, $reader, $version): HardwareRelease {
            $release = new HardwareRelease(['hardware_type' => 'reader', 'version' => $version, 'uploaded_by_person_id' => $merged['person']->id, 'uploaded_by_integration_key_id' => null]);
            $release->save();
            $reader->fill(['release_id' => $release->id, 'release_ordered_at' => CarbonImmutable::now(), 'release_ordered_by_person_id' => $merged['person']->id]);
            $reader->save();

            return $release;
        });

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged['person'], $merged['person']));

        $this->assertSame($kept->id, $reader->refresh()->release_ordered_by_person_id);
        $this->assertSame($kept->id, $release->refresh()->uploaded_by_person_id);
        DB::transaction(static function () use ($reader, $release): void {
            $reader->fill(['release_id' => null, 'release_ordered_at' => null, 'release_ordered_by_person_id' => null]);
            $reader->save();
            $release->delete();
        });
    }
}
