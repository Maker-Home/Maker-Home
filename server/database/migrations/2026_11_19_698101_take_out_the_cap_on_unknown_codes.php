<?php

/*
 * The cap on scanned codes that belong to nobody, and the separate limit on refused credentials, are gone
 * (docs/design.md SEC-7, SEC-28): every rate limit class limits failures by a number of its own, and a
 * refused scan or a refused credential is a failure of its class. What was stored for them goes.
 *
 * As the system's doing, through the records' audit path, so the trail says it went: the stored values of
 * the settings of the cap's two numbers, of its alert and of the old limit's number, and each take and note
 * left on an item of the security events queue that names a security event of the removed type. From the
 * working tables go the security events of that type, and the rows that count their items as posted.
 *
 * A database with none of these changes nothing, and running it again finds nothing to delete.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\Queues\QueueItemAssignment;
use App\Models\Queues\QueueItemNote;
use App\Models\Settings\Setting;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noUnknownCodeCap';

    /** The settings removed: the cap's two numbers, its alert, and the old limit's number. */
    private const array SETTINGS = [
        'rateLimitCheckInUnknownCodesPerHour',
        'rateLimitCheckInUnknownCodesPerDay',
        'securityAlertAtUnknownCodesCapReached',
        'rateLimitBadCredentialPerMinute',
    ];

    /** The removed type of security event. */
    private const string EVENT_TYPE = 'unknownCodesCapReached';

    /** The queue the events were items of, and the type of record its items name. */
    private const string QUEUE = 'securityEvents';

    /** The type of record a security event's queue item names. */
    private const string RECORD_TYPE = 'securityEvent';

    /**
     * Delete what was stored for the cap and the old limit.
     */
    public function up(): void
    {
        $store = app(WorkingStore::class);
        /** @var list<string> $ids */
        $ids = array_values(array_map(strval(...), DB::table('security_events')->where('type', self::EVENT_TYPE)->orderBy('id')->pluck('public_id')->all()));

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($ids): void {
            foreach ((new Setting)->newQuery()->whereIn('name', self::SETTINGS)->orderBy('id')->get() as $setting) {
                $setting->delete();
            }
            if ($ids === []) {
                return;
            }
            foreach ([new QueueItemAssignment, new QueueItemNote] as $model) {
                foreach ($model->newQuery()->where('queue_key', self::QUEUE)->where('record_type', self::RECORD_TYPE)->whereIn('record_reference', $ids)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
            }
        });

        foreach ($ids as $id) {
            $store->write(WorkingTable::QueueItemsCounted, static fn (Builder $counted): int => $counted->where('queue_key', self::QUEUE)
                ->whereRaw('starts_with(item_origin, ?)', ['queueItem.'.self::QUEUE.'.'.self::RECORD_TYPE.'.'.$id.'.'])->delete());
        }
        $store->write(WorkingTable::SecurityEvents, static fn (Builder $events): int => $events->where('type', self::EVENT_TYPE)->delete());
    }
};
