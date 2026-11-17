<?php

/*
 * A legacy subscription's move to a saved method is worked out and never recorded, and an admin can record
 * that one ended at the payment company where no report said so (docs/design.md PAY-56, PAY-59, R184).
 *
 * The column `moved_at` of `legacy_subscriptions` is dropped: nothing set it, since no operation moves a
 * member. The permission to move one's own subscription goes with its operation, so it is deleted, through
 * the records' audit path, wherever a role holds it apart. Two columns are added for an end an admin
 * records: `ended_on`, the day the admin says it ended at the company, and `end_note`, the admin's note.
 * `ended_at` stays when the end was recorded, which a report of the company gives as its own time. A day
 * and a note are kept only beside an end, and a note only beside a day.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noLegacySubscriptionMove';

    /** The permission withdrawn. */
    private const string PERMISSION = 'money.legacySubscription.move';

    /**
     * Delete the permission's holdings, drop the column and add the two.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach ((new RolePermissionApart)->newQuery()->where('permission', self::PERMISSION)->orderBy('id')->get() as $holding) {
                $holding->delete();
            }
        });

        Schema::table('legacy_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('moved_at');
            $table->date('ended_on')->nullable();
            $table->text('end_note')->nullable();
        });
        DB::statement('ALTER TABLE legacy_subscriptions ADD CONSTRAINT legacy_subscriptions_end_day CHECK (ended_on IS NULL OR ended_at IS NOT NULL)');
        DB::statement('ALTER TABLE legacy_subscriptions ADD CONSTRAINT legacy_subscriptions_end_note CHECK (end_note IS NULL OR ended_on IS NOT NULL)');
    }
};
