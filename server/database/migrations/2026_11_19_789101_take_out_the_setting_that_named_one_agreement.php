<?php

/*
 * Nothing names one agreement for events to ask (docs/design.md ACC-30, AGR-4): what a place requires is
 * what its areas list, so the registrations part's setting that named one agreement goes, and the notice of
 * a birthday into another age band names its last part signAgain.
 *
 * As the system's doing, the stored value of the old setting is deleted through the records' audit path, so
 * the trail says it went, and so is each wording an admin saved of the age band notice, whose part was named
 * otherwise before. It leaves the trail and every message already sent. A fresh install has none of these.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Notifications\NotificationWording;
use App\Models\Settings\Setting;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noSettingNamesOneAgreement';

    /** The setting that goes. */
    private const string SETTING = 'eventWaiverAgreement';

    /** The notice whose saved wordings go. */
    private const string NOTICE = 'person.ageBandChanging';

    /**
     * Delete the old setting's stored value and the age band notice's saved wordings.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ((new Setting)->newQuery()->where('name', self::SETTING)->orderBy('id')->get() as $setting) {
                $setting->delete();
            }
            foreach ((new NotificationWording)->newQuery()->where('notification_key', self::NOTICE)->orderBy('id')->get() as $wording) {
                $wording->delete();
            }
        });
    }
};
