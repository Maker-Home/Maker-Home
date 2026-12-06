<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\IntegrationKeys\IntegrationKey;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The hardware's records pass the audit census (docs/design.md AUD-9, R51): a piece's and a release's,
 * every column declared, no default and no foreign key that acts.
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
}
