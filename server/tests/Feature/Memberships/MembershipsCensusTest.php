<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\WorkingTable;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The memberships part's records pass the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; and its one working
 * table is on the list of working tables.
 */
final class MembershipsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['plans', 'plan_grace_periods', 'memberships', 'membership_periods', 'membership_period_corrections', 'membership_invitations'];

    public function test_every_memberships_model_declares_every_column_and_reference(): void
    {
        $models = [Plan::class, PlanGracePeriod::class, Membership::class, MembershipPeriod::class, MembershipPeriodCorrection::class, MembershipInvitation::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_no_memberships_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertNotContains('membership_announcements', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_the_announcements_table_is_working_state_on_the_list(): void
    {
        $this->assertSame(WorkingTable::MembershipAnnouncements, WorkingTable::from('membership_announcements'));
        $this->assertTrue(Schema::hasTable('membership_announcements'));
    }
}
