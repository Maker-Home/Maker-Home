<?php

/*
 * No image of an identity document is taken or kept (docs/design.md MEM-18): the record of a check, its
 * type, who checked it and when, is all there is. An image was a file of the file store under the
 * purpose identityDocumentImage, with no table or column of its own, so there is nothing to drop. No
 * image was ever kept on any database, since the setting that allowed one started at the record alone.
 * The migration first makes sure of that: where a stored file of that purpose is found, it stops with a
 * message saying how many, and changes nothing, so that no image is left behind with nothing to reach it.
 *
 * Otherwise, as the system's doing, each of these is deleted through the records' audit path, so the
 * trail says it went: the stored value of the setting identityDocumentKeep, the wordings, preferences and
 * shared places of the notice that told a person their image was opened, and the two permissions of
 * opening and keeping an image wherever a role holds them apart. The hook of an opening is taken out of
 * each webhook subscription's list, and its announcements and deliveries out of the hooks' working
 * tables, since no hook of that name is announced now. A fresh install has none of these, and changes
 * nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\Hooks\WebhookSubscription;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationPreference;
use App\Models\Notifications\NotificationWording;
use App\Models\Settings\Setting;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noIdentityDocumentImage';

    /** The purpose an image was kept under in the file store. */
    private const string PURPOSE = 'identityDocumentImage';

    /** The setting that chose what was kept of a document. */
    private const string SETTING = 'identityDocumentKeep';

    /** The notice of an opening. */
    private const string NOTICE = 'security.identityDocumentOpened';

    /** The two permissions of an image. */
    private const array PERMISSIONS = ['members.identityDocument.open', 'members.identityDocument.set'];

    /** The hook of an opening. */
    private const string HOOK = 'identityDocument.opened';

    /**
     * Stop where an image is kept; otherwise delete what was stored for images.
     *
     * @throws RuntimeException When a stored file of an image is found.
     */
    public function up(): void
    {
        $images = DB::table('stored_files')->where('purpose', self::PURPOSE)->count();
        if ($images > 0) {
            throw new RuntimeException("{$images} image(s) of an identity document are kept in the file store, and no image of one may be kept now. Nothing was changed. Remove them before this upgrade is run again.");
        }

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $kept = [
                [new Setting, 'name', [self::SETTING]],
                [new NotificationWording, 'notification_key', [self::NOTICE]],
                [new NotificationPreference, 'notification_key', [self::NOTICE]],
                [(new NotificationDestination)->setTable(Schema::hasTable('notification_shared_places') ? 'notification_shared_places' : 'notification_destinations'), 'notification_key', [self::NOTICE]],
            ];
            foreach ($kept as [$model, $column, $values]) {
                foreach ($model->newQuery()->whereIn($column, $values)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
                DB::table('role_permissions_apart')->whereIn('permission', self::PERMISSIONS)->delete();
            }
            foreach ((new WebhookSubscription)->newQuery()->whereJsonContains('hooks', self::HOOK)->orderBy('id')->get() as $subscription) {
                $subscription->hooks = array_values(array_filter($subscription->hooks, static fn (string $hook): bool => $hook !== self::HOOK));
                $subscription->save();
            }
        });

        $store = app(WorkingStore::class);
        $store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries->where('hook_name', self::HOOK)->delete());
        $store->write(WorkingTable::HookOutbox, static fn (Builder $outbox): int => $outbox->where('name', self::HOOK)->delete());
    }
};
