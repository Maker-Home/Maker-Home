<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemTake;
use App\Models\Settings\Setting;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The database change that takes out what was stored for the cap on scanned codes that belong to nobody and
 * for the old limit on refused credentials (docs/design.md SEC-7, SEC-28): before it runs, a stored event
 * of the removed type and a stored value of a removed setting are passed over by every read and fail none;
 * it deletes the four settings' stored values, the events of the removed type, and the takes, notes and
 * posted counts of their queue items, and leaves every other event and its item; and run twice it finds
 * nothing more to delete.
 *
 * The rows are written through their own paths, inside a transaction the test rolls back.
 */
final class UnknownCodeCapMigrationTest extends RateLimitsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_698101_take_out_the_cap_on_unknown_codes.php';

    /** The settings it takes out. */
    private const array SETTINGS = ['rateLimitCheckInUnknownCodesPerHour', 'rateLimitCheckInUnknownCodesPerDay', 'securityAlertAtUnknownCodesCapReached', 'rateLimitBadCredentialPerMinute'];

    /** The removed type of security event, as it was stored. */
    private const string REMOVED = 'unknownCodesCapReached';

    public function test_before_it_runs_the_stale_rows_are_passed_over_and_it_takes_them_out_once_leaving_the_rest(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->hold($adminId, Permission::SystemSecurityEventView);
        $admin = (int) DB::table('people')->where('public_id', $adminId->value)->value('id');
        $subject = $this->ownAddress();
        DB::beginTransaction();
        try {
            $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
            $kept = $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::BadCredential, null, null, $subject);
            $this->assertInstanceOf(PublicId::class, $kept);
            $stale = $this->ids->next()->value;
            $store = $this->app->make(WorkingStore::class);
            $store->write(WorkingTable::SecurityEvents, fn (Builder $table): bool => $table->insert(['public_id' => $stale, 'type' => self::REMOVED, 'subject' => 'person '.$this->ids->next()->value.' per hour', 'count' => 1, 'first_at' => now(), 'last_at' => now(), 'window_ends_at' => now()->addHour()]));
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($stale, $kept, $admin, $store): void {
                foreach ([$stale, $kept->value] as $reference) {
                    $row = ['queue_key' => 'securityEvents', 'record_type' => 'securityEvent', 'record_reference' => $reference, 'person_id' => $admin];
                    (new QueueItemTake([...$row, 'taken_at' => now()]))->save();
                    (new QueueItemNote([...$row, 'text' => 'Looked at.']))->save();
                    $store->write(WorkingTable::QueueItemsCounted, static fn (Builder $table): bool => $table->insert(['queue_key' => 'securityEvents', 'transport_id' => 'sample', 'place' => 'sample', 'item_origin' => 'queueItem.securityEvents.securityEvent.'.$reference.'.1', 'created_at' => now()]));
                }
                foreach (self::SETTINGS as $name) {
                    $setting = new Setting(['name' => $name]);
                    $setting->value = '1';
                    $setting->save();
                }
            });
            $this->permissions->reach($adminId, $kept);

            $this->assertSame($kept->value, $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::BadCredential, null, null, $subject)?->value, 'The queue reads its items past the stale event.');
            $this->callOperation('GET', '/api/v1/securityEvents/'.$kept->value, headers: $as)->assertStatus(200);
            $this->callOperation('GET', '/api/v1/securityEvents/'.$stale, headers: $as)->assertStatus(404);
            $this->app->forgetInstance(SettingsReader::class);
            foreach (self::SETTINGS as $name) {
                $this->assertFalse($this->app->make(SettingsReader::class)->has($name), 'A removed setting is not declared, and its stored value is passed over.');
            }

            $window = $this->app->make(MigrationWindow::class);
            foreach ([1, 2] as $run) {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
            }

            $this->assertSame(0, DB::table('settings')->whereIn('name', self::SETTINGS)->count(), 'The stored values of the four settings go.');
            $this->assertSame(0, DB::table('security_events')->where('type', self::REMOVED)->count(), 'The events of the removed type go.');
            $this->assertSame(1, DB::table('security_events')->where('public_id', $kept->value)->count(), 'Another event stays.');
            foreach (['queue_item_takes', 'queue_item_notes'] as $table) {
                $this->assertSame([$kept->value], DB::table($table)->where('queue_key', 'securityEvents')->whereIn('record_reference', [$stale, $kept->value])->pluck('record_reference')->all(), "In {$table} only the other event's row stays.");
            }
            $this->assertSame(['queueItem.securityEvents.securityEvent.'.$kept->value.'.1'], DB::table('queue_items_counted')->where('transport_id', 'sample')->pluck('item_origin')->all(), 'Only the other item\'s posted count stays.');
        } finally {
            DB::rollBack();
        }
    }
}
