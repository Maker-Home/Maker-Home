<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\AuditAction;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The database change that takes out claiming (database/migrations/2026_11_16_770101_take_out_claiming.php,
 * docs/design.md D283), run on a database that still holds the old shape: the table of invitations with
 * one in it, a sign-in link that claimed a record, a stored value of a setting of claiming, a wording, a
 * preference and a shared place of a notice of claiming, a role holding a permission of claiming apart,
 * and a waiting and a failed job of claiming. After it, each record is gone through the audit trail as
 * the system's doing, the table is dropped and the jobs are gone; what is not claiming's stays.
 *
 * The old shape is built with plain statements, inside the window the migrator opens, because no code
 * writes it any more, and inside a transaction the test rolls back.
 */
final class NoClaimingMigrationTest extends MembershipsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_16_770101_take_out_claiming.php';

    public function test_everything_claiming_stored_goes_through_the_audit_trail_and_the_rest_stays(): void
    {
        $person = $this->people->person();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldShape($person->id));

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertFalse(Schema::hasTable('claim_invitations'));
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $deleted = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:noClaiming' && $entry->action === AuditAction::Deleted) {
                    $deleted[$entry->recordType][] = $entry->recordPublicId;
                }
            }
            ksort($deleted);
            $this->assertSame([
                'claimInvitation' => [$old['invitation']],
                'notificationPreference' => [$old['preference']],
                'notificationSharedPlace' => [$old['place']],
                'notificationWording' => [$old['wording']],
                'rolePermissionApart' => [$old['apart']],
                'setting' => [$old['setting']],
                'signInLink' => [$old['claimLink']],
            ], ApiTestCase::withoutTags($deleted), 'Each record of claiming is deleted through the audit trail, as the system\'s doing.');
            $this->assertSame(1, DB::table('sign_in_links')->where('public_id', $old['otherLink'])->count(), 'A link of another type stays.');
            $this->assertSame(1, DB::table('role_permissions_apart')->where('public_id', $old['otherApart'])->count(), 'Another permission held apart stays.');
            $this->assertSame(0, DB::table('jobs')->whereIn('id', $old['jobs'])->count(), 'The waiting jobs of claiming go.');
            $this->assertSame(1, DB::table('jobs')->where('id', $old['otherJob'])->count(), 'Another waiting job stays.');
            $this->assertSame(0, DB::table('failed_jobs')->where('uuid', $old['failed'])->count(), 'The failed job of claiming goes.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Build the old shape and fill it.
     *
     * @param  int  $personKey  The person the rows name.
     * @return array{invitation: string, claimLink: string, otherLink: string, setting: string, wording: string, preference: string, place: string, apart: string, otherApart: string, jobs: list<int>, otherJob: int, failed: string}
     */
    private function oldShape(int $personKey): array
    {
        Schema::create('claim_invitations', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('sign_in_link_id')->nullable()->constrained('sign_in_links');
            $table->text('held_back')->nullable();
            $table->timestampsTz(6);
        });
        $now = now();
        $id = fn (): string => $this->ids->next()->value;
        $link = function (string $type) use ($id, $personKey, $now): array {
            $publicId = $id();

            return [$publicId, DB::table('sign_in_links')->insertGetId(['public_id' => $publicId, 'person_id' => $personKey, 'type' => $type, 'fingerprint' => hash('sha256', $publicId), 'expires_at' => $now->addDay(), 'new_address' => 'brought@example.org', 'created_at' => $now, 'updated_at' => $now])];
        };
        [$claimLink, $claimLinkId] = $link('claim');
        [$otherLink] = $link('signIn');
        $invitation = $id();
        DB::table('claim_invitations')->insert(['public_id' => $invitation, 'person_id' => $personKey, 'sign_in_link_id' => $claimLinkId, 'held_back' => null, 'created_at' => $now, 'updated_at' => $now]);
        $setting = $id();
        DB::table('settings')->insert(['public_id' => $setting, 'name' => 'claimLinkSeconds', 'value' => '86400', 'encrypted_value' => null, 'created_at' => $now, 'updated_at' => $now]);
        $wording = $id();
        DB::table('notification_wordings')->insert(['public_id' => $wording, 'notification_key' => 'signIn.claimLink', 'version' => 'long', 'subject' => 'Ready', 'body' => 'Open {link}', 'created_at' => $now, 'updated_at' => $now]);
        $preference = $id();
        DB::table('notification_preferences')->insert(['public_id' => $preference, 'person_id' => $personKey, 'notification_key' => 'claims.recordClaimed', 'channels' => 'email', 'created_at' => $now, 'updated_at' => $now]);
        $plugin = DB::table('plugins')->insertGetId(['public_id' => $id(), 'name' => 'Transport'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
        $place = $id();
        DB::table('notification_shared_places')->insert(['public_id' => $place, 'notification_key' => 'claims.recordClaimed', 'plugin_id' => $plugin, 'place' => 'members', 'created_at' => $now, 'updated_at' => $now]);
        $role = DB::table('roles')->insertGetId(['public_id' => $id(), 'name' => 'Sample Role '.bin2hex(random_bytes(4)), 'members_level' => 'none', 'money_level' => 'none', 'events_level' => 'none', 'certifications_level' => 'none', 'access_level' => 'none', 'messages_level' => 'none', 'reports_level' => 'none', 'system_level' => 'none', 'created_at' => $now, 'updated_at' => $now]);
        $apart = $id();
        $otherApart = $id();
        DB::table('role_permissions_apart')->insert([
            ['public_id' => $apart, 'role_id' => $role, 'permission' => 'members.claim.invite', 'created_at' => $now, 'updated_at' => $now],
            ['public_id' => $otherApart, 'role_id' => $role, 'permission' => 'members.person.view', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $job = static fn (string $class): int => DB::table('jobs')->insertGetId(['queue' => 'signInPagesTest', 'payload' => json_encode(['displayName' => $class], JSON_THROW_ON_ERROR), 'attempts' => 0, 'available_at' => $now->getTimestamp(), 'created_at' => $now->getTimestamp()]);
        $jobs = [$job('App\\Jobs\\Claims\\SendClaimInvitation'), $job('App\\Jobs\\Claims\\TellOfClaim'), $job('App\\Jobs\\SignInPages\\SendClaimLink')];
        $otherJob = $job('App\\Jobs\\SignInPages\\SendSignInLink');
        $failed = (string) bin2hex(random_bytes(16));
        DB::table('failed_jobs')->insert(['uuid' => $failed, 'connection' => 'database', 'queue' => 'signInPagesTest', 'payload' => json_encode(['displayName' => 'App\\Jobs\\Claims\\TellOfClaim'], JSON_THROW_ON_ERROR), 'exception' => 'Gone.', 'failed_at' => $now]);

        return ['invitation' => $invitation, 'claimLink' => $claimLink, 'otherLink' => $otherLink, 'setting' => $setting, 'wording' => $wording, 'preference' => $preference, 'place' => $place, 'apart' => $apart, 'otherApart' => $otherApart, 'jobs' => $jobs, 'otherJob' => $otherJob, 'failed' => $failed];
    }
}
