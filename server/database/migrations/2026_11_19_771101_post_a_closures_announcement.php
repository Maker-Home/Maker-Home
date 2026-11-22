<?php

/*
 * A closure is announced by an announcement posted with it, and a lifted one by a reopening announcement
 * (docs/design.md EVT-27, MSG-12), so a closure keeps the announcements it posted in place of their texts.
 *
 * Closures on a development database are deleted, their texts with them: they were declared with no
 * announcement, so none can name one, and the new column it must name could not be added beside them. They
 * are deleted through the records' audit path as the system's doing, so the trail says they went. Then
 * `announcement` and `reopening_announcement` go, and `announcement_id`, which every closure names, and
 * `reopening_announcement_id`, which a lifted one names, are added, each naming one announcement no other
 * closure names. `closures_lifted_whole` is made again: a closure lifted names exactly one who lifted it and
 * its reopening announcement, and one not lifted names neither. No foreign key acts (R51).
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Closures\Closure;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:closureAnnouncement';

    /**
     * Delete the closures, and keep the announcements in place of the texts.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ((new Closure)->newQuery()->orderBy('id')->get() as $closure) {
                $closure->delete();
            }
        });
        DB::statement('ALTER TABLE closures DROP CONSTRAINT IF EXISTS closures_lifted_whole');
        Schema::table('closures', static function (Blueprint $table): void {
            $table->dropColumn(['announcement', 'reopening_announcement']);
        });
        Schema::table('closures', static function (Blueprint $table): void {
            $table->foreignId('announcement_id')->unique()->constrained('announcements');
            $table->foreignId('reopening_announcement_id')->nullable()->unique()->constrained('announcements');
        });
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_lifted_whole CHECK ((lifted_at IS NULL) = (lifted_by_person_id IS NULL AND lifted_by_integration_key_id IS NULL) AND (lifted_at IS NULL) = (reopening_announcement_id IS NULL))');
    }
};
