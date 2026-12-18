<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\Referable;
use App\Models\People\Person;
use App\Services\Audit\AuditRecordNames;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\Audit\AuditedNote;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\UndeclaredThing;
use Tests\Support\Audit\UnreferencedLink;
use Tests\TestCase;

/**
 * Every record model declares the audit class of every column of its table (docs/design.md AUD-9), every
 * one that is referable is registered for the name the trail gives it, and every one is named in the trail in
 * one of the three ways (AUD-7).
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class AuditedModelCensusTest extends TestCase
{
    /** The record types of the agreements' old tables, whose models only committed migrations may name (CNT-7), so no part registers them for a name. */
    private const array OLD_TABLES = ['agreement', 'agreementVersion'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
    }

    public function test_every_record_model_declares_every_column(): void
    {
        $models = [...AuditedModelCensus::applicationModels(), AuditedThing::class, AuditedLink::class, AuditedNote::class];

        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_every_referable_record_model_is_registered_for_its_name_in_the_trail(): void
    {
        $names = $this->app->make(AuditRecordNames::class);
        $referable = array_values(array_filter(AuditedModelCensus::applicationModels(), static fn (string $model): bool => is_subclass_of($model, Referable::class)));

        $this->assertContains(Person::class, $referable);
        $this->assertSame([], array_values(array_filter($referable, static fn (string $model): bool => ! $names->has((new $model)->getAuditRecordType()))));
    }

    public function test_every_record_model_is_named_in_the_trail(): void
    {
        $models = array_values(array_filter(AuditedModelCensus::applicationModels(), static fn (string $model): bool => ! in_array((new $model)->getAuditRecordType(), self::OLD_TABLES, true)));

        $this->assertSame([], AuditedModelCensus::nameFindings($models, $this->app->make(AuditRecordNames::class)));
    }

    public function test_a_model_named_nowhere_and_a_child_of_a_parent_with_no_name_are_found(): void
    {
        $names = new AuditRecordNames;
        $names->addThroughParent(AuditedNote::class);

        $this->assertSame([
            AuditedThing::class.': is not named in the audit trail; register it with AuditRecordNames or declare auditParent()',
            AuditedNote::class.': its parent '.AuditedThing::class.' has no name of its own',
        ], AuditedModelCensus::nameFindings([AuditedThing::class, AuditedNote::class], $names));
    }

    public function test_a_model_with_an_undeclared_column_is_found(): void
    {
        $this->assertSame(
            [UndeclaredThing::class.': nickname has no audit class'],
            AuditedModelCensus::findings([UndeclaredThing::class]),
        );
    }

    public function test_no_record_table_has_a_column_the_database_fills_or_a_foreign_key_that_acts(): void
    {
        $tables = AuditedModelCensus::recordTables();

        $this->assertContains('audit_entries', $tables);
        $this->assertContains('audit_sensitive_values', $tables);
        $this->assertContains('audit_test_links', $tables);
        $this->assertNotContains('jobs', $tables);
        $this->assertSame([], AuditedModelCensus::tableFindings($tables));
    }

    public function test_a_column_the_database_fills_and_a_foreign_key_that_acts_are_found(): void
    {
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS census_probe;
            CREATE TABLE IF NOT EXISTS census_probe.defaulted (
                id bigserial PRIMARY KEY,
                public_id text NOT NULL DEFAULT 'none',
                name text NOT NULL DEFAULT 'unnamed',
                made_at timestamptz DEFAULT now(),
                name_length integer GENERATED ALWAYS AS (length(name)) STORED,
                plain text
            );
            CREATE TABLE IF NOT EXISTS census_probe.acting (
                id bigserial PRIMARY KEY,
                removed_with_id bigint REFERENCES audit_test_things ON DELETE CASCADE,
                emptied_with_id bigint REFERENCES audit_test_things ON UPDATE SET NULL,
                refused_id bigint REFERENCES audit_test_things ON DELETE RESTRICT,
                plain_id bigint REFERENCES audit_test_things
            );
            SQL));

        $this->assertSame([
            'census_probe.defaulted: name has a database default; a record\'s default is set on its model',
            'census_probe.defaulted: made_at has a database default; a record\'s default is set on its model',
            'census_probe.defaulted: name_length is generated by the database; a record\'s every value is written by its model',
            'census_probe.acting: acting_emptied_with_id_fkey acts on update (set null); a record changes only through its audit path',
            'census_probe.acting: acting_removed_with_id_fkey acts on delete (cascade); a record changes only through its audit path',
        ], AuditedModelCensus::tableFindings(['census_probe.defaulted', 'census_probe.acting']));
    }

    public function test_a_model_with_an_undeclared_reference_is_found(): void
    {
        $this->assertSame(
            [UnreferencedLink::class.': audited_thing_id refers to another row and declares no reference', UnreferencedLink::class.': job_id refers to another row and declares no reference'],
            AuditedModelCensus::findings([UnreferencedLink::class]),
        );
    }
}
