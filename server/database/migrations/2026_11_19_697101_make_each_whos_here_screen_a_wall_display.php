<?php

/*
 * The who's-here screen is now one screen a wall display shows (docs/design.md HW-14, HW-9). So every
 * piece of hardware of the type whosHereScreen becomes a wallDisplay, its screen set to the layout whosHere
 * with no values, which holds its key to the roster as before. Nothing else of it changes, and its keys
 * stay: they were given access.presence.view, the one permission a wall display's layouts need. Each
 * change is a write of the record through the audit path, as the system's doing. Run again, it finds no
 * piece of the old type and writes nothing. It names the types and the layout as plain strings. The
 * column of the type holds no check of its values, so none is changed. The kept answers of adding
 * hardware are forgotten, since one may still name the old type, which no client reads any more.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Hardware\Hardware;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:wallDisplay';

    /** The type each piece was. */
    private const string OLD_TYPE = 'whosHereScreen';

    /** The type it becomes. */
    private const string NEW_TYPE = 'wallDisplay';

    /** The operations whose kept answers may name the old type. */
    private const array KEPT_ANSWERS = ['addHardware'];

    /** The layout it shows. */
    private const string LAYOUT = 'whosHere';

    /**
     * Make each who's-here screen a wall display that shows who's here.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ((new Hardware)->newQuery()->where('type', self::OLD_TYPE)->orderBy('id')->lockForUpdate()->get() as $hardware) {
                $hardware->type = self::NEW_TYPE;
                $hardware->screen_layout = self::LAYOUT;
                $hardware->screen_values = [];
                $hardware->save();
            }
        });
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
