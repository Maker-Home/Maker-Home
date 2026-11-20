<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Models\Memberships\Membership;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database change that makes every assigned membership a sponsored one
 * (database/migrations/2026_11_18_310101_make_every_assigned_membership_sponsored.php, docs/design.md
 * MEM-11, D309), run on a database that still holds the old shape: the column of the type, its check of
 * the three types, the check that held the type, the reason and the assigner together, a membership of
 * each type, one paid for, a kept answer and a cached value. After it the column and its check are gone,
 * every assigned membership keeps its reason, its assigner and its spans and is sponsored, the paid one is
 * as it was, a reason is still held with an assigner, and the kept answers and the cache are empty.
 *
 * The old shape is built with plain statements, inside the window the migrator opens, because no code
 * writes it any more, and inside a transaction the test rolls back.
 */
final class SponsoredOnlyMigrationTest extends MembershipsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_310101_make_every_assigned_membership_sponsored.php';

    public function test_a_membership_of_each_old_type_is_sponsored_with_its_reason_and_nothing_of_the_type_is_left(): void
    {
        $admin = $this->people->person();
        $types = ['sponsored', 'scholarship', 'volunteer'];
        $assigned = array_map(fn (): Membership => $this->fixture->assigned($admin), $types);
        $paid = $this->fixture->inGoodStanding();
        $periods = DB::table('membership_periods')->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $assigned))->orderBy('id')->get()->all();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $window->during(static function () use ($assigned, $types): void {
                DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_assignment_whole');
                DB::statement('ALTER TABLE memberships ADD COLUMN assignment_type text');
                // Memberships other tests of the run left, assigned by a key, could not exist under the old schema.
                DB::update('UPDATE memberships SET assignment_reason = NULL, assigned_by_integration_key_id = NULL WHERE assignment_reason IS NOT NULL AND assigned_by_person_id IS NULL');
                DB::update("UPDATE memberships SET assignment_type = 'volunteer' WHERE assignment_reason IS NOT NULL");
                foreach ($assigned as $place => $membership) {
                    DB::update('UPDATE memberships SET assignment_type = ? WHERE id = ?', [$types[$place], $membership->id]);
                }
                DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_type_known CHECK (assignment_type IS NULL OR assignment_type IN ('sponsored', 'scholarship', 'volunteer'))");
                DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_whole CHECK ((assignment_type IS NULL) = (assignment_reason IS NULL) AND (assignment_type IS NULL) = (assigned_by_person_id IS NULL))');
                $now = now()->toDateTimeString();
                DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => 'assignMembership', 'key' => 'k-'.bin2hex(random_bytes(4)), 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"assignment":{"type":"volunteer"}}', 'created_at' => $now]);
                DB::table('cache')->insert(['key' => 'mh-cache-old-assignment-'.bin2hex(random_bytes(4)), 'value' => 'volunteer', 'expiration' => 0]);
            });

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertFalse(Schema::hasColumn('memberships', 'assignment_type'));
            $this->assertSame(0, (int) DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'memberships_assignment_type_known'"));
            foreach ($assigned as $membership) {
                $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
                $this->assertTrue($stored->isSponsored());
                $this->assertSame(['Sample assignment.', $admin->id], [$stored->assignment_reason, $stored->assigned_by_person_id]);
            }
            $this->assertEquals($periods, DB::table('membership_periods')->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $assigned))->orderBy('id')->get()->all(), 'Each keeps its spans.');
            $this->assertFalse($this->stored(Membership::class)->whereKey($paid->id)->sole()->isSponsored(), 'One paid for is as it was.');
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM idempotency_keys'));
            $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM cache'));
            $this->assertTrue($this->refusesAReasonAlone($paid), 'A reason is held with who assigned it.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Whether the check refuses a reason without an assigner, tried inside a savepoint that is rolled back.
     *
     * @param  Membership  $membership  A membership that holds neither.
     */
    private function refusesAReasonAlone(Membership $membership): bool
    {
        return (bool) $this->app->make(MigrationWindow::class)->during(static function () use ($membership): bool {
            DB::beginTransaction();
            try {
                DB::update("UPDATE memberships SET assignment_reason = 'Alone.' WHERE id = ?", [$membership->id]);

                return false;
            } catch (QueryException $refused) {
                return str_contains($refused->getMessage(), 'memberships_assignment_whole');
            } finally {
                DB::rollBack();
            }
        });
    }
}
