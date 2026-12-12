<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\AuditAction;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Support\Notifications\NotificationCatalogue;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The database change that takes out the purchases' own notice of a purchase not given
 * (database/migrations/2026_11_19_668101_take_out_the_notice_of_a_purchase_not_given.php, docs/design.md
 * PAY-24), run on a database that still holds what the notice left: a wording, a preference and a shared
 * place kept under its key, and a job that would have sent it, waiting and failed. After it, each record is gone through the
 * audit trail as the system's doing, the job is gone, and what another notice keeps stays. The catalogue
 * holds no such notice.
 *
 * The old rows are written with plain statements, inside the window the migrator opens, because no code
 * writes them any more, and inside a transaction the test rolls back.
 */
final class PurchaseNotGivenNoticeMigrationTest extends PurchasesTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_668101_take_out_the_notice_of_a_purchase_not_given.php';

    public function test_what_the_notice_left_goes_through_the_audit_trail_and_another_notices_stays(): void
    {
        $this->assertNull($this->app->make(NotificationCatalogue::class)->find('purchase.unfulfilled'), 'The catalogue holds no notice of a purchase not given.');
        $person = $this->people->person();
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
                if ($entry->actor->cause === 'migration:noPurchaseNotGivenNotice' && $entry->action === AuditAction::Deleted) {
                    $deleted[$entry->recordType][] = $entry->recordPublicId;
                }
            }
            ksort($deleted);
            $this->assertSame([
                'notificationDestination' => [$old['place']],
                'notificationPreference' => [$old['preference']],
                'notificationWording' => [$old['wording']],
            ], ApiTestCase::withoutTags($deleted), 'Each record the notice left is deleted through the audit trail, as the system\'s doing.');
            $this->assertSame(1, DB::table('notification_wordings')->where('public_id', $old['otherWording'])->count(), 'Another notice\'s wording stays.');
            $this->assertSame(0, DB::table('jobs')->where('id', $old['job'])->count(), 'The job that would have sent it goes.');
            $this->assertSame(1, DB::table('jobs')->where('id', $old['otherJob'])->count(), 'Another job stays.');
            $this->assertSame(0, DB::table('failed_jobs')->where('id', $old['failedJob'])->count(), 'The job that failed to send it goes.');
            $this->assertSame(1, DB::table('failed_jobs')->where('id', $old['otherFailedJob'])->count(), 'Another failed job stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write the rows the notice left, and some that are not its.
     *
     * @param  int  $personKey  The person the preference is of.
     * @return array{wording: string, preference: string, place: string, otherWording: string, job: int, otherJob: int, failedJob: int, otherFailedJob: int}
     */
    private function oldRows(int $personKey): array
    {
        $now = now();
        $id = fn (): string => $this->unknownId()->value;
        $wording = $id();
        $otherWording = $id();
        DB::table('notification_wordings')->insert([
            ['public_id' => $wording, 'notification_key' => 'purchase.unfulfilled', 'version' => 'long', 'subject' => 'Your payment', 'body' => 'Hello.', 'created_at' => $now, 'updated_at' => $now],
            ['public_id' => $otherWording, 'notification_key' => 'payment.received', 'version' => 'long', 'subject' => 'Your payment', 'body' => 'Hello.', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $preference = $id();
        DB::table('notification_preferences')->insert(['public_id' => $preference, 'person_id' => $personKey, 'notification_key' => 'purchase.unfulfilled', 'channels' => 'email', 'created_at' => $now, 'updated_at' => $now]);
        $plugin = DB::table('plugins')->insertGetId(['public_id' => $id(), 'name' => 'Transport'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
        $place = $id();
        DB::table('notification_destinations')->insert(['public_id' => $place, 'notification_key' => 'purchase.unfulfilled', 'plugin_id' => $plugin, 'destination' => 'members', 'created_at' => $now, 'updated_at' => $now]);
        $job = static fn (string $class): int => DB::table('jobs')->insertGetId(['queue' => 'default-'.bin2hex(random_bytes(4)), 'payload' => json_encode(['displayName' => $class, 'data' => ['command' => 'O:0:""']], JSON_THROW_ON_ERROR), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now->getTimestamp(), 'created_at' => $now->getTimestamp()]);

        $failed = static fn (string $class): int => DB::table('failed_jobs')->insertGetId(['uuid' => bin2hex(random_bytes(16)), 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => $class, 'data' => ['command' => 'O:0:""']], JSON_THROW_ON_ERROR), 'exception' => 'Failed.', 'failed_at' => $now]);

        return ['wording' => $wording, 'preference' => $preference, 'place' => $place, 'otherWording' => $otherWording, 'job' => $job('App\\Jobs\\Purchases\\SendPurchaseNotice'), 'otherJob' => $job('App\\Jobs\\Ledger\\SendLedgerNotice'),
            'failedJob' => $failed('App\\Jobs\\Purchases\\SendPurchaseNotice'), 'otherFailedJob' => $failed('App\\Jobs\\Ledger\\SendLedgerNotice')];
    }
}
