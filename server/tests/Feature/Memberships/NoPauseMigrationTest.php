<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\AuditAction;
use App\Enums\Memberships\Standing;
use App\Enums\WorkingTable;
use App\Models\Hooks\WebhookSubscription;
use App\Models\Memberships\Membership;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database change that takes out pausing a membership
 * (database/migrations/2026_11_15_610101_take_out_pausing_a_membership.php, docs/design.md D241), run on
 * a database that still holds the old shape: the plan's column that allowed a pause, the table of pauses
 * with a pause in it, a webhook subscription to the two hooks of a pause and its end, a claim that a
 * pause was announced, and a waiting delivery of one. After it, each pause is gone through the audit
 * trail, its table and the plan's column are dropped, a paused membership stands on its paid periods
 * alone, and nothing stored names the two hooks.
 *
 * The old shape is built with plain statements, inside the window the migrator opens, because no code
 * writes it any more, and inside a transaction the test rolls back.
 */
final class NoPauseMigrationTest extends MembershipsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_15_610101_take_out_pausing_a_membership.php';

    public function test_a_paused_membership_stands_on_its_paid_periods_and_nothing_of_a_pause_is_left(): void
    {
        $paidAhead = $this->fixture->inGoodStanding();
        $pastItsLastPaidDay = $this->fixture->inGrace();
        $long = $this->fixture->lapsed();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldShape([$paidAhead, $pastItsLastPaidDay, $long]));

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertFalse(Schema::hasTable('membership_pauses'));
            $this->assertFalse(Schema::hasColumn('plans', 'allows_pause'));
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $deleted = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:noMembershipPause' && $entry->recordKind === 'membershipPause' && $entry->action === AuditAction::Deleted) {
                    $deleted[] = $entry->recordPublicId;
                }
            }
            $this->assertSame($old['pauses'], $deleted, 'Each pause is deleted through the audit trail, as the system\'s doing.');
            $standings = $this->app->make(MembershipStandings::class);
            $now = new \DateTimeImmutable;
            $this->assertSame(Standing::Good, $standings->membershipAt($paidAhead, $now), 'Paid ahead, it is in good standing again.');
            $this->assertSame(Standing::Grace, $standings->membershipAt($pastItsLastPaidDay, $now), 'Past its last paid day, it is in the grace that follows it.');
            $this->assertSame(Standing::Lapsed, $standings->membershipAt($long, $now), 'Past that grace, it is lapsed.');

            $kept = (new WebhookSubscription)->newQuery()->where('public_id', $old['kept'])->sole();
            $this->assertSame(['person.created'], $kept->hooks, 'A subscription keeps the hooks it chose that are still announced.');
            $this->assertNull($kept->removed_at);
            $emptied = (new WebhookSubscription)->newQuery()->where('public_id', $old['emptied'])->sole();
            $this->assertNotNull($emptied->removed_at, 'A subscription that chose nothing else is removed.');
            $this->assertNull($emptied->encrypted_signing_secret);
            $this->assertSame(['person.created'], (new WebhookSubscription)->newQuery()->where('public_id', $old['untouched'])->sole()->hooks);

            $this->assertSame(0, DB::table('membership_announcements')->whereIn('hook', ['membership.paused', 'membership.resumed'])->count());
            $this->assertSame(1, DB::table('membership_announcements')->where('membership_id', $paidAhead->id)->where('hook', 'membership.started')->count(), 'A claim of another hook stays.');
            $this->assertSame(0, DB::table('hook_deliveries')->where('hook_name', 'membership.paused')->count());
            $this->assertSame(0, DB::table('hook_outbox')->whereIn('name', ['membership.paused', 'membership.resumed'])->count());
            $this->assertSame(1, DB::table('hook_outbox')->where('public_id', $old['otherHook'])->count(), 'An announcement of another hook stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Build the old shape and fill it: a pause of each membership from two days ago with no day to resume
     * on, the subscriptions, the claims, and an announcement with its delivery.
     *
     * @param  list<Membership>  $memberships  The memberships to pause.
     * @return array{pauses: list<string>, kept: string, emptied: string, untouched: string, otherHook: string} The public ids looked for after.
     */
    private function oldShape(array $memberships): array
    {
        Schema::table('plans', static function (Blueprint $table): void {
            $table->boolean('allows_pause')->nullable();
        });
        DB::statement('UPDATE plans SET allows_pause = true');
        Schema::create('membership_pauses', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->date('starts_on');
            $table->date('resumes_on')->nullable();
            $table->text('reason');
            $table->foreignId('paused_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);
        });
        $now = now();
        $pauses = [];
        foreach ($memberships as $membership) {
            $pause = $this->ids->next()->value;
            DB::table('membership_pauses')->insert(['public_id' => $pause, 'membership_id' => $membership->id, 'starts_on' => $this->fixture->day(-2), 'resumes_on' => null, 'reason' => 'Away for a while.', 'paused_by_person_id' => null, 'created_at' => $now, 'updated_at' => $now]);
            $pauses[] = $pause;
        }

        $subscription = function (array $hooks) use ($now): array {
            $publicId = $this->ids->next()->value;
            $id = DB::table('webhook_subscriptions')->insertGetId(['public_id' => $publicId, 'address' => 'https://hooks.example.test/'.$publicId, 'hooks' => json_encode($hooks, JSON_THROW_ON_ERROR), 'carries_personal_data' => false, 'encrypted_signing_secret' => 'sealed', 'created_at' => $now, 'updated_at' => $now]);

            return [$publicId, $id];
        };
        [$kept, $keptId] = $subscription(['membership.paused', 'person.created', 'membership.resumed']);
        [$emptied] = $subscription(['membership.resumed']);
        [$untouched] = $subscription(['person.created']);

        $announcement = function (string $name) use ($now): array {
            $publicId = $this->ids->next()->value;
            $id = DB::table('hook_outbox')->insertGetId(['public_id' => $publicId, 'name' => $name, 'version' => 1, 'happened_at' => $now, 'ids' => '{}', 'changed_fields' => '[]', 'facts' => '{}', 'created_at' => $now]);

            return [$publicId, $id];
        };
        [, $pausedId] = $announcement('membership.paused');
        [$otherHook] = $announcement('person.created');
        DB::table('hook_deliveries')->insert(['public_id' => $this->ids->next()->value, 'webhook_subscription_id' => $keptId, 'hook_outbox_id' => $pausedId, 'hook_name' => 'membership.paused', 'body' => '{}', 'state' => 'waiting', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);

        $paidAhead = $memberships[0];
        $this->app->make(WorkingStore::class)->write(WorkingTable::MembershipAnnouncements, fn (Builder $claims): bool => $claims->insert([
            ['membership_id' => $paidAhead->id, 'hook' => 'membership.paused', 'follows' => 'pause:'.$this->fixture->day(-2), 'on_day' => $this->fixture->day(-2)],
            ['membership_id' => $paidAhead->id, 'hook' => 'membership.started', 'follows' => 'membership', 'on_day' => $this->fixture->day(-10)],
        ]));

        return ['pauses' => $pauses, 'kept' => $kept, 'emptied' => $emptied, 'untouched' => $untouched, 'otherHook' => $otherHook];
    }
}
