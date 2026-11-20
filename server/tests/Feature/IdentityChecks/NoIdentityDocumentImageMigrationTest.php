<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\AuditAction;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The database change that keeps no image of an identity document
 * (database/migrations/2026_11_18_390101_keep_no_image_of_an_identity_document.php, docs/design.md
 * MEM-18), run on a database that still holds what images left: a stored value of the setting of what
 * was kept, a wording, a preference and a shared place of the notice of an opening, a role holding the
 * two permissions of an image apart, a webhook subscription to the hook of an opening, and an
 * announcement and a delivery of that hook. After it, each record is gone through the audit trail as
 * the system's doing, the hook is out of the subscription and the working tables, and what is not an
 * image's stays. Where a stored file of an image is found, it stops and changes nothing.
 *
 * The old rows are written with plain statements, inside the window the migrator opens, because no code
 * writes them any more, and inside a transaction the test rolls back.
 */
final class NoIdentityDocumentImageMigrationTest extends IdentityChecksTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_390101_keep_no_image_of_an_identity_document.php';

    public function test_what_images_left_goes_through_the_audit_trail_and_the_rest_stays(): void
    {
        $person = $this->person();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldRows($person->id));

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $deleted = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:noIdentityDocumentImage' && $entry->action === AuditAction::Deleted) {
                    $deleted[$entry->recordType][] = $entry->recordPublicId;
                }
            }
            ksort($deleted);
            sort($deleted['rolePermissionApart']);
            $aparts = $old['aparts'];
            sort($aparts);
            $this->assertSame([
                'notificationPreference' => [$old['preference']],
                'notificationSharedPlace' => [$old['place']],
                'notificationWording' => [$old['wording']],
                'rolePermissionApart' => $aparts,
                'setting' => [$old['setting']],
            ], ApiTestCase::withoutTags($deleted), 'Each record an image left is deleted through the audit trail, as the system\'s doing.');
            $this->assertSame(1, DB::table('role_permissions_apart')->where('public_id', $old['otherApart'])->count(), 'Another permission held apart stays.');
            $hooks = json_decode((string) DB::table('webhook_subscriptions')->where('public_id', $old['subscription'])->value('hooks'), true, 4, JSON_THROW_ON_ERROR);
            $this->assertSame(['person.created'], $hooks, 'The subscription keeps its other hooks.');
            $this->assertSame(0, DB::table('hook_outbox')->where('public_id', $old['announcement'])->count(), 'The announcement of an opening goes.');
            $this->assertSame(0, DB::table('hook_deliveries')->where('public_id', $old['delivery'])->count(), 'The delivery of an opening goes.');
            $this->assertSame(1, DB::table('hook_outbox')->where('public_id', $old['otherAnnouncement'])->count(), 'Another announcement stays.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_it_stops_and_changes_nothing_where_an_image_is_kept(): void
    {
        $person = $this->person();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldRows($person->id));
            $now = now();
            $plugin = $window->during(fn (): int => DB::table('plugins')->insertGetId(['public_id' => $this->ids->next()->value, 'name' => 'Disk'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]));
            $window->during(fn (): bool => DB::table('stored_files')->insert(['public_id' => $this->ids->next()->value, 'purpose' => 'identityDocumentImage', 'owner_id' => 1, 'file_type' => 'jpeg', 'size_bytes' => 10, 'sha256' => null, 'plugin_id' => $plugin, 'location' => bin2hex(random_bytes(8)), 'kept_size_bytes' => 40, 'kept_sha256' => str_repeat('b', 64), 'encrypted_key' => 'sealed', 'created_at' => $now, 'updated_at' => $now]));

            try {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
                $this->fail('The migration runs on where an image is kept.');
            } catch (\RuntimeException $stopped) {
                $this->assertStringContainsString('1 image(s) of an identity document are kept', $stopped->getMessage());
            }

            $this->assertSame(1, DB::table('settings')->where('public_id', $old['setting'])->count(), 'The setting stays.');
            $this->assertSame(count($old['aparts']), DB::table('role_permissions_apart')->whereIn('public_id', $old['aparts'])->count(), 'The permissions stay.');
            $this->assertSame(1, DB::table('hook_outbox')->where('public_id', $old['announcement'])->count(), 'The announcement stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write the rows images left, and some that are not theirs.
     *
     * @param  int  $personKey  The person the rows name.
     * @return array{setting: string, wording: string, preference: string, place: string, aparts: list<string>, otherApart: string, subscription: string, announcement: string, delivery: string, otherAnnouncement: string}
     */
    private function oldRows(int $personKey): array
    {
        $now = now();
        $id = fn (): string => $this->ids->next()->value;
        $setting = $id();
        DB::table('settings')->where('name', 'identityDocumentKeep')->delete();
        DB::table('settings')->insert(['public_id' => $setting, 'name' => 'identityDocumentKeep', 'value' => 'record', 'encrypted_value' => null, 'created_at' => $now, 'updated_at' => $now]);
        $wording = $id();
        DB::table('notification_wordings')->insert(['public_id' => $wording, 'notification_key' => 'security.identityDocumentOpened', 'version' => 'long', 'subject' => 'Opened', 'body' => 'Hello {name}.', 'created_at' => $now, 'updated_at' => $now]);
        $preference = $id();
        DB::table('notification_preferences')->insert(['public_id' => $preference, 'person_id' => $personKey, 'notification_key' => 'security.identityDocumentOpened', 'channels' => 'email', 'created_at' => $now, 'updated_at' => $now]);
        $plugin = DB::table('plugins')->insertGetId(['public_id' => $id(), 'name' => 'Transport'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
        $place = $id();
        DB::table('notification_shared_places')->insert(['public_id' => $place, 'notification_key' => 'security.identityDocumentOpened', 'plugin_id' => $plugin, 'place' => 'members', 'created_at' => $now, 'updated_at' => $now]);
        $role = DB::table('roles')->insertGetId(['public_id' => $id(), 'name' => 'Sample Role '.bin2hex(random_bytes(4)), 'members_level' => 'none', 'money_level' => 'none', 'events_level' => 'none', 'certifications_level' => 'none', 'access_level' => 'none', 'messages_level' => 'none', 'reports_level' => 'none', 'system_level' => 'none', 'created_at' => $now, 'updated_at' => $now]);
        $aparts = [$id(), $id()];
        $otherApart = $id();
        DB::table('role_permissions_apart')->insert([
            ['public_id' => $aparts[0], 'role_id' => $role, 'permission' => 'members.identityDocument.open', 'created_at' => $now, 'updated_at' => $now],
            ['public_id' => $aparts[1], 'role_id' => $role, 'permission' => 'members.identityDocument.set', 'created_at' => $now, 'updated_at' => $now],
            ['public_id' => $otherApart, 'role_id' => $role, 'permission' => 'members.person.view', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $subscription = $id();
        $subscriptionKey = DB::table('webhook_subscriptions')->insertGetId(['public_id' => $subscription, 'address' => 'https://hooks.example.org/in', 'hooks' => json_encode(['identityDocument.opened', 'person.created'], JSON_THROW_ON_ERROR), 'carries_personal_data' => false, 'encrypted_signing_secret' => null, 'created_at' => $now, 'updated_at' => $now]);
        $outbox = static fn (string $publicId, string $name): int => DB::table('hook_outbox')->insertGetId(['public_id' => $publicId, 'name' => $name, 'version' => 1, 'happened_at' => $now, 'ids' => '{}', 'changed_fields' => '[]', 'facts' => '{}', 'created_at' => $now]);
        $announcement = $id();
        $announcementKey = $outbox($announcement, 'identityDocument.opened');
        $otherAnnouncement = $id();
        $outbox($otherAnnouncement, 'person.created');
        $delivery = $id();
        DB::table('hook_deliveries')->insert(['public_id' => $delivery, 'webhook_subscription_id' => $subscriptionKey, 'hook_outbox_id' => $announcementKey, 'hook_name' => 'identityDocument.opened', 'body' => '{}', 'state' => 'delivered', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now]);

        return ['setting' => $setting, 'wording' => $wording, 'preference' => $preference, 'place' => $place, 'aparts' => $aparts, 'otherApart' => $otherApart, 'subscription' => $subscription, 'announcement' => $announcement, 'delivery' => $delivery, 'otherAnnouncement' => $otherAnnouncement];
    }
}
