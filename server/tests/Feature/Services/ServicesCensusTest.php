<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The services part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * price and a grace to nothing or more, and a unit's number to its own within its service.
 */
final class ServicesCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['services', 'service_terms', 'service_units'];

    /** The part's record models. */
    private const array MODELS = [Service::class, ServiceTerm::class, ServiceUnit::class];

    public function test_every_services_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_services_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_price_and_a_grace_are_nothing_or_more_and_a_number_is_its_own_among_units_in_use(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK ((price_amount >= 0))', $definition('service_terms_price_not_below_nothing'));
        $this->assertSame('CHECK ((grace_period_seconds >= 0))', $definition('services_grace_not_below_nothing'));
        $index = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['service_units_number_own_within_service']);
        $this->assertStringContainsString('UNIQUE INDEX', $index);
        $this->assertStringContainsString('lower(number)', $index);
        $this->assertStringContainsString('WHERE (retired_at IS NULL)', $index);
    }
}
