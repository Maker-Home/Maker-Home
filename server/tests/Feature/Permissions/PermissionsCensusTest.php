<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermissionApart;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The permissions part's records pass the audit census (docs/design.md AUD-9, R51): every column
 * declared, every reference declared, no column the database fills, no foreign key that acts, and
 * nothing derived stored: no permission a role gives and no last use (PRM-8).
 */
final class PermissionsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['roles', 'role_permissions_apart', 'role_grants', 'role_needed_certifications'];

    public function test_every_permissions_model_declares_every_column_and_reference(): void
    {
        $models = [Role::class, RolePermissionApart::class, RoleGrant::class, RoleNeededCertification::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_no_permissions_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_nothing_derived_is_stored(): void
    {
        foreach (self::TABLES as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/(last_used|gives|given_permissions|is_admin|^age|_age$|band)/', $column, "{$table}.{$column}");
            }
        }
    }
}
