<?php

/*
 * The buyer of a purchase whose payment could not be applied is told by the ledger's one message of a
 * payment not applied (docs/design.md PAY-24), so the purchases' own notice of a purchase not given,
 * purchase.unfulfilled, goes.
 *
 * As the system's doing, each wording, preference and shared place kept under that notice's key is deleted
 * through the records' audit path, so the trail says it went. From the working tables go the jobs that
 * would have sent it, waiting or failed, since the job's class is gone and a retry could not run. It
 * leaves the trail and every message already sent. A fresh install has none of these, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationPreference;
use App\Models\Notifications\NotificationWording;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noPurchaseNotGivenNotice';

    /** The notice that goes. */
    private const string NOTICE = 'purchase.unfulfilled';

    /** The job that sent it. */
    private const string JOB = 'App\\Jobs\\Purchases\\SendPurchaseNotice';

    /**
     * Delete what was kept under the notice, and the jobs that would have sent it.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ([new NotificationWording, new NotificationPreference, (new NotificationDestination)->setTable(Schema::hasTable('notification_shared_places') ? 'notification_shared_places' : 'notification_destinations')] as $model) {
                foreach ($model->newQuery()->where('notification_key', self::NOTICE)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
            }
        });

        // A payload's text is searched and never read as JSON: it may hold an escaped NUL, which PostgreSQL's
        // JSON types refuse.
        $store = app(WorkingStore::class);
        foreach ([WorkingTable::Jobs, WorkingTable::FailedJobs] as $table) {
            $store->write($table, static fn (Builder $jobs): int => $jobs
                ->whereRaw('position(? IN payload) > 0', ['"displayName":'.json_encode(self::JOB, JSON_THROW_ON_ERROR)])->delete());
        }
    }
};
