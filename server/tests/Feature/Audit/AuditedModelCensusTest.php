<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\UndeclaredThing;
use Tests\Support\Audit\UnreferencedLink;
use Tests\TestCase;

/**
 * Every record model declares the audit class of every column of its table (docs/design.md AUD-9).
 */
final class AuditedModelCensusTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
    }

    public function test_every_record_model_declares_every_column(): void
    {
        $models = [...AuditedModelCensus::applicationModels(), AuditedThing::class, AuditedLink::class];

        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_a_model_with_an_undeclared_column_is_found(): void
    {
        $this->assertSame(
            [UndeclaredThing::class.': nickname has no audit class'],
            AuditedModelCensus::findings([UndeclaredThing::class]),
        );
    }

    public function test_a_model_with_an_undeclared_reference_is_found(): void
    {
        $this->assertSame(
            [UnreferencedLink::class.': audited_thing_id refers to another row and declares no reference', UnreferencedLink::class.': job_id refers to another row and declares no reference'],
            AuditedModelCensus::findings([UnreferencedLink::class]),
        );
    }
}
