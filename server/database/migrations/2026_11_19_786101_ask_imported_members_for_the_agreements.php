<?php

/*
 * A member who came from the import is asked for the agreements the areas at the top list, not for one
 * waiver (docs/design.md MIG-24, ACC-30), so nothing of it is named for a waiver. The record of an access
 * check says whether the agreements were not asked: `access_records.waiver_not_asked` becomes
 * `agreements_not_asked`, with its check.
 *
 * As the system's doing, each wording, preference and shared place kept under the three old notices that
 * asked for the waiver is deleted through the records' audit path, so the trail says they went, and so is
 * the stored value of the old setting of the day from which the doors ask. From the working table of the
 * notices sent go the rows of the three old notices, so the asking starts again under the new notice. It
 * leaves the trail and every message already sent. A fresh install has none of these.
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
    private const string CAUSE = 'migration:importedMembersAskedForAgreements';

    /** The notices that go. */
    private const array NOTICES = ['imports.waiverAsked', 'imports.waiverAskedMinor', 'imports.waiverAskedGuardian'];

    /** The setting that goes. */
    private const string SETTING = 'importedMembersWaiverAskedFrom';

    /**
     * Rename the record's mark, and delete what was kept under the old notices and the old setting.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE access_records RENAME COLUMN waiver_not_asked TO agreements_not_asked');
        DB::statement('ALTER TABLE access_records RENAME CONSTRAINT access_records_waiver_not_asked_names_a_person TO access_records_agreements_not_asked_names_a_person');

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ([new NotificationWording, new NotificationPreference, (new NotificationDestination)->setTable(Schema::hasTable('notification_shared_places') ? 'notification_shared_places' : 'notification_destinations')] as $model) {
                foreach ($model->newQuery()->whereIn('notification_key', self::NOTICES)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
            }
            foreach ((new Setting)->newQuery()->where('name', self::SETTING)->orderBy('id')->get() as $setting) {
                $setting->delete();
            }
        });

        app(WorkingStore::class)->write(WorkingTable::ImportedMemberNotices, static fn (Builder $sent): int => $sent->whereIn('notification_key', self::NOTICES)->delete());
    }
};
