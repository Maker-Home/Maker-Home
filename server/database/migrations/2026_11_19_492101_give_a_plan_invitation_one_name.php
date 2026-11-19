<?php

/*
 * An invitation to a place on a plan keeps one name, the legal name the payer gave (docs/design.md MEM-2,
 * MEM-13, OPS-11). The column `membership_invitations.first_name` is renamed `legal_name` in place and
 * holds the first and the last name joined by one space, with the spaces at the ends of each and of the
 * whole removed, so a last name left empty leaves no space behind. The column `last_name` is then dropped.
 * No row of the table is added or removed.
 *
 * The kept answers of the keyed operations whose answer holds a membership, and with it its invitations,
 * are removed, since an invitation's answer no longer holds `firstName` and `lastName`, and Laravel's
 * cache is emptied. No job and no hook carries the names, so nothing waiting is refused. Audit entries keep
 * the names they were written with, and the rename writes one entry of its own, as the system's doing,
 * naming the column and the fields with their new name. Run again, it finds nothing left to rename and
 * writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:giveAPlanInvitationOneName';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_19_492101_give_a_plan_invitation_one_name';

    /** The keyed operations whose answers were kept for a repeat and that hold a membership. */
    private const array KEPT_ANSWERS = ['assignMembership', 'addMembershipPerson', 'sendMembershipPersonSetUpLink', 'createPerson'];

    /**
     * Join the two names into the legal name, drop the last name, remove the kept answers, and write the
     * rename's entry.
     */
    public function up(): void
    {
        if (Schema::hasColumn('membership_invitations', 'first_name')) {
            DB::update("UPDATE membership_invitations SET first_name = btrim(btrim(first_name) || ' ' || btrim(last_name))");
            Schema::table('membership_invitations', function (Blueprint $table): void {
                $table->renameColumn('first_name', 'legal_name');
            });
        }
        if (Schema::hasColumn('membership_invitations', 'last_name')) {
            Schema::table('membership_invitations', function (Blueprint $table): void {
                $table->dropColumn('last_name');
            });
        }
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');

        $renamed = [
            'column.membership_invitations.first_name' => ['membership_invitations.first_name', 'membership_invitations.legal_name'],
            'column.membership_invitations.last_name' => ['membership_invitations.last_name', 'membership_invitations.legal_name'],
            'field.membershipInvitation.firstName' => ['firstName', 'legalName'],
            'field.membershipInvitation.lastName' => ['lastName', 'legalName'],
            'field.addMembershipPerson.firstName' => ['firstName', 'legalName'],
            'field.addMembershipPerson.lastName' => ['lastName', 'legalName'],
        ];
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
    }
};
