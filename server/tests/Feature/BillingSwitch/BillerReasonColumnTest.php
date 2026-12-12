<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Memberships\MembershipBiller;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\BillerReasonColumn;
use App\Services\Memberships\MembershipService;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * The reason a membership's biller changed, while its column is pending and once it is there
 * (docs/design.md MIG-14; docs/codingStandards.md, Code survives a pending migration): until the migration
 * has run, a change of biller is made as before and keeps no reason; the migration, run again, changes
 * nothing.
 */
final class BillerReasonColumnTest extends BillingSwitchTestCase
{
    /** The migration that adds the column. */
    private const string MIGRATION = '2026_11_19_667101_keep_why_a_membership_s_biller_changed.php';

    public function test_while_the_column_is_pending_a_change_of_biller_is_made_and_keeps_no_reason(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE memberships DROP COLUMN biller_reason');
            });
            $this->swap(BillerReasonColumn::class, new BillerReasonColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(MembershipService::class);
            $this->app->forgetInstance(MembershipRepository::class);

            $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::Here, 'Not kept yet.');

            $this->assertSame(MembershipBiller::Here->value, DB::table('memberships')->where('id', $membership->id)->value('billed_by'), 'The biller changes as before.');
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
                (require database_path('migrations/'.self::MIGRATION))->up();
            });
            $this->assertTrue(Schema::hasColumn('memberships', 'biller_reason'));
            $this->assertNull(DB::table('memberships')->where('id', $membership->id)->value('biller_reason'));
        } finally {
            DB::rollBack();
        }
    }
}
