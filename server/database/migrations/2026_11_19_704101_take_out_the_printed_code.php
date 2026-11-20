<?php

/*
 * The printed code is withdrawn (docs/design.md D308, ACC-4): a member's code is their badge, and the
 * credentials a reader recognizes are the badge, the access card and the class pass. What was stored for
 * the printed code goes, and nothing takes its place.
 *
 * As the system's doing, through the records' audit path, so the trail says it went: each access record
 * and each check-in whose credential is of the type `printedCode`; the type on every piece of hardware
 * that reads it, a list left empty given the list a new piece of its type starts from; and the two
 * permissions of the printed code wherever they are stored, held apart by a role, carried by a
 * certification or given to an integration key. A type and a permission are read as the plain words they
 * are stored as, since the code no longer knows them. A check-in's type was allowed to be the printed
 * code, so a signature request made at one may exist: it first lets go of the check-in and stays the
 * person's request, as one made for a person is.
 *
 * The table `printed_codes` is dropped whole: it held a fingerprint of each code with the person it was
 * for, and nothing of a row is written anywhere on its way out. The check on a check-in's type is written
 * again without it. The answers kept for a repeat are forgotten: those of the three operations of the
 * printed code, and those of the operations whose answer could name the type (adding a piece of
 * hardware, setting what it reads, and checking a person in at a class). The Leaving queue stores nothing
 * for what a person holds, so it has nothing to take out. The data is a development site's: no printed
 * code was made outside development. A database with none of these changes nothing but the schema, and
 * running it again finds nothing more.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\Catalogue\HardwareType;
use App\Enums\CredentialType;
use App\Models\Access\AccessRecord;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermissionApart;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\SignatureRequest;
use App\Services\Audit\AuditedConnection;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noPrintedCode';

    /** The type of credential that goes, as it is stored. */
    private const string TYPE = 'printedCode';

    /** The two permissions of the printed code, as they are stored. */
    private const array PERMISSIONS = ['access.printedCode.view', 'access.printedCode.manage'];

    /** The operations whose kept answers go: the printed code's own, and those whose answer could name the type. */
    private const array KEPT_ANSWERS = ['makePrintedCode', 'listPrintedCodes', 'revokePrintedCode', 'addHardware', 'setHardwareCredentialTypes', 'checkInRegistration'];

    /** The check on the type of code scanned at a check-in. */
    private const string CHECK_IN_TYPE = 'event_check_ins_credential_type';

    /**
     * Take out every row and value of the printed code, drop its table and write the check-in's check again.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach ((new AccessRecord)->newQuery()->where('credential_type', self::TYPE)->orderBy('id')->get() as $record) {
                $this->deleteKept($record);
            }
            foreach ((new EventCheckIn)->newQuery()->where('credential_type', self::TYPE)->orderBy('id')->get() as $checkIn) {
                foreach ((new SignatureRequest)->newQuery()->where('event_check_in_id', $checkIn->getKey())->orderBy('id')->get() as $request) {
                    $request->event_check_in_id = null;
                    $request->save();
                }
                $checkIn->mergeCasts(['credential_type' => 'string']);
                $checkIn->delete();
            }
            foreach ((new Hardware)->newQuery()->whereRaw('credential_types @> ?::jsonb', [json_encode([self::TYPE], JSON_THROW_ON_ERROR)])->orderBy('id')->get() as $piece) {
                $this->stopReading($piece);
            }
            foreach ([new RolePermissionApart, new CertificationPermissionApart] as $model) {
                foreach ($model->newQuery()->whereIn('permission', self::PERMISSIONS)->orderBy('id')->get() as $held) {
                    $held->delete();
                }
            }
            foreach ((new IntegrationKey)->newQuery()->orderBy('id')->get() as $key) {
                /** @var list<string> $permissions */
                $permissions = $key->permissions;
                $kept = array_values(array_diff($permissions, self::PERMISSIONS));
                if ($kept !== $permissions) {
                    $key->permissions = $kept;
                    $key->save();
                }
            }
        });

        Schema::dropIfExists('printed_codes');
        DB::statement('ALTER TABLE event_check_ins DROP CONSTRAINT IF EXISTS '.self::CHECK_IN_TYPE);
        DB::statement('ALTER TABLE event_check_ins ADD CONSTRAINT '.self::CHECK_IN_TYPE." CHECK (credential_type IN ('badge', 'classPass', 'accessCard'))");
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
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
        $record->mergeCasts(['credential_type' => 'string']);
        $key = $record->getKey();
        $connection->recordServices()->auditPath->write($record, AuditAction::Deleted, static function () use ($key): bool {
            if (DB::delete('DELETE FROM access_records WHERE id = ?', [$key]) !== 1) {
                throw new LogicException('The access record to delete was not found.');
            }

            return true;
        });
    }

    /**
     * Take the type out of what a piece of hardware reads, keeping the rest in their order; a list left
     * empty is given the one a new piece of its type starts from.
     *
     * @param  Hardware  $piece  The piece, as loaded.
     */
    private function stopReading(Hardware $piece): void
    {
        /** @var list<string> $reads */
        $reads = $piece->credential_types ?? [];
        $kept = array_values(array_filter($reads, static fn (string $type): bool => $type !== self::TYPE));
        if ($kept === []) {
            $type = HardwareType::from((string) $piece->getRawOriginal('type'));
            $piece->readCredentialTypes($type->startingCredentialTypes());
        } else {
            $piece->credential_types = $kept;
        }
        $piece->save();
    }
};
