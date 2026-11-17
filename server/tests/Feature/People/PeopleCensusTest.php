<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\People\Suspension;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The people part's records pass the audit census (docs/design.md AUD-9, R51): every column declared,
 * every reference declared, no column the database fills, no foreign key that acts, and nothing about
 * an age or a standing stored (AGE-1, MEM-10).
 */
final class PeopleCensusTest extends TestCase
{
    /** The columns that hold an age group as a person gave it, never as their age, each with why. */
    private const array GIVEN_NOT_DERIVED = ['household_members.added_as_age_band' => 'the age group the payer added the person in, which a date of birth is held to and which is never read as their age (MEM-2, AGE-1)'];

    /** The part's record tables. */
    private const array TABLES = ['people', 'contact_points', 'households', 'household_members', 'guardianships', 'suspensions', 'sign_in_address_checks', 'sign_in_address_changes'];

    public function test_every_people_model_declares_every_column_and_reference(): void
    {
        $models = [Person::class, ContactPoint::class, Household::class, HouseholdMember::class, Guardianship::class, Suspension::class, SignInAddressCheck::class, SignInAddressChange::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_no_people_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_no_age_band_or_standing_is_stored(): void
    {
        foreach (self::TABLES as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                if (isset(self::GIVEN_NOT_DERIVED[$table.'.'.$column])) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('/(^age|_age$|band|minor|adult|is_suspended|standing)/', $column, "{$table}.{$column}");
            }
        }
    }
}
