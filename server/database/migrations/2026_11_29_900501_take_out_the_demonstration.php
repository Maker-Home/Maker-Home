<?php

/*
 * A piece of hardware is told what to show while it waits, and nothing more (docs/design.md HW-9). What
 * was stored for a demonstration goes, and nothing takes its place.
 *
 * Each access record refused with the reason `keyInDemonstration` is deleted as the system's doing,
 * through the records' audit path, so the trail says it went; the reason is read as the plain word it is
 * stored as, since the code no longer knows it. The stored value of the setting of how long one lasted
 * goes, and the answers kept for a repeat of the operations that answer a piece of hardware are
 * forgotten. The two columns of `hardware` are dropped, and their check with them. A permission of a
 * demonstration still stored on a role, a certification or a key is left, since a stored permission the
 * catalogue no longer holds is read as none. A database with none of these changes nothing but the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\CredentialType;
use App\Models\Access\AccessRecord;
use App\Services\Audit\AuditedConnection;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noDemonstration';

    /** The reason of a check refused during a demonstration, as it is stored. */
    private const string REASON = 'keyInDemonstration';

    /** The stored setting of how long a demonstration lasted. */
    private const string SETTING = 'keyDemonstrationMinutes';

    /** The operations whose kept answers go: a demonstration's own, and those that answer a piece of hardware. */
    private const array KEPT_ANSWERS = ['startHardwareDemonstration', 'endHardwareDemonstration', 'addHardware', 'unlockHardware', 'lockHardware', 'installHardwareRelease'];

    /**
     * Take out every row and value of a demonstration and drop its columns.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach ((new AccessRecord)->newQuery()->where('reason', self::REASON)->orderBy('id')->get() as $record) {
                $this->deleteKept($record);
            }
        });

        DB::table('settings')->where('name', self::SETTING)->delete();
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        Schema::table('hardware', static function (Blueprint $table): void {
            $table->dropColumn(['demonstration_name', 'demonstration_ends_at']);
        });
    }

    /**
     * Delete one access record through the audit path: one statement and one entry. A record of a check
     * is never removed by its model, which refuses it, so the row is removed through the path itself.
     *
     * @param  AccessRecord  $record  The record, as loaded.
     *
     * @throws LogicException When the record is not on the guarded connection, or the statement removed no row.
     */
    private function deleteKept(AccessRecord $record): void
    {
        $connection = $record->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new LogicException('A record is written only on the guarded connection.');
        }
        $record->mergeCasts(['reason' => 'string']);
        $key = $record->getKey();
        $connection->recordServices()->auditPath->write($record, AuditAction::Deleted, static function () use ($key): bool {
            if (DB::delete('DELETE FROM access_records WHERE id = ?', [$key]) !== 1) {
                throw new LogicException('The access record to delete was not found.');
            }

            return true;
        });
    }
};
