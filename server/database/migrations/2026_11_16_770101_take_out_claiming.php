<?php

/*
 * Claiming a record the move brought is taken out (docs/design.md D283, D286, MIG-4): a person brought
 * over signs in with the address on their record in the old system, which the import gives them, and
 * sets a password by "forgot password". What was stored for claiming goes.
 *
 * As the system's doing, each of these is deleted through the records' audit path, so the trail says it
 * went: every invitation to claim, every sign-in link that claimed a record, the stored values of the
 * three settings of claiming, the wordings, preferences and shared places of its two notices, and the
 * two permissions of claiming wherever a role holds them apart. The table of invitations is then dropped,
 * and the waiting and failed jobs of the three classes that sent and told of claims are taken out of the
 * queue's working tables, since no class runs them now. A message already sent stays, as every message
 * does. A fresh install has none of these, and changes nothing but the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\AuditedRecord;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditClass;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationPreference;
use App\Models\Notifications\NotificationWording;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\Settings\Setting;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditReference;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noClaiming';

    /** The three settings of claiming. */
    private const array SETTINGS = ['claimLinkSeconds', 'claimNotSeenDays', 'claimInvitationRunMost'];

    /** The two notices of claiming. */
    private const array NOTICES = ['signIn.claimLink', 'claims.recordClaimed'];

    /** The two permissions of claiming. */
    private const array PERMISSIONS = ['members.claim.view', 'members.claim.invite'];

    /** The names the three jobs of claiming are queued under, as their payloads spell them. */
    private const array JOBS = ['SendClaimInvitation', 'TellOfClaim', 'SendClaimLink'];

    /**
     * Delete what claiming stored, drop its table and take its jobs out of the queue.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach (self::invitation()->newQuery()->orderBy('id')->get() as $invitation) {
                $invitation->delete();
            }
            foreach (self::link()->newQuery()->where('type', 'claim')->orderBy('id')->get() as $link) {
                $link->delete();
            }
            $kept = [
                [new Setting, 'name', self::SETTINGS],
                [new NotificationWording, 'notification_key', self::NOTICES],
                [new NotificationPreference, 'notification_key', self::NOTICES],
                [(new NotificationDestination)->setTable(Schema::hasTable('notification_shared_places') ? 'notification_shared_places' : 'notification_destinations'), 'notification_key', self::NOTICES],
            ];
            foreach ($kept as [$model, $column, $values]) {
                foreach ($model->newQuery()->whereIn($column, $values)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
                DB::table('role_permissions_apart')->whereIn('permission', self::PERMISSIONS)->delete();
            }
        });
        Schema::drop('claim_invitations');

        $store = app(WorkingStore::class);
        foreach ([WorkingTable::Jobs, WorkingTable::FailedJobs] as $table) {
            $store->write($table, static function (Builder $jobs): int {
                foreach (self::JOBS as $job) {
                    $jobs->orWhere('payload', 'like', '%'.$job.'%');
                }

                return $jobs->delete();
            });
        }
    }

    /**
     * An invitation to claim as it was stored, made a record here so that its deletion is written
     * through the audit path under the type the trail already names it by.
     */
    private static function invitation(): Model&AuditedRecord
    {
        return new #[Table('claim_invitations')] class extends Model implements AuditedRecord
        {
            use Audited;
            use HasPublicId;

            /**
             * Each column's audit class, as the invitation declared them.
             *
             * @return array<string, AuditClass>
             */
            #[Override]
            public static function auditClasses(): array
            {
                return [
                    'public_id' => AuditClass::Ordinary,
                    'person_id' => AuditClass::Ordinary,
                    'sign_in_link_id' => AuditClass::Ordinary,
                    'held_back' => AuditClass::Ordinary,
                    'created_at' => AuditClass::Ordinary,
                    'updated_at' => AuditClass::Ordinary,
                ];
            }

            /**
             * What each reference column refers to.
             *
             * @return array<string, AuditReference>
             */
            #[Override]
            public static function auditReferences(): array
            {
                return [
                    'person_id' => AuditReference::toRecord(Person::class),
                    'sign_in_link_id' => AuditReference::toRecord(SignInLink::class),
                ];
            }

            /**
             * The type the trail names an invitation by.
             */
            #[Override]
            public function getAuditRecordType(): string
            {
                return 'claimInvitation';
            }
        };
    }

    /**
     * A sign-in link read with its type as plain text, since the type that claimed a record is no longer
     * one the link's own model reads, made a record here under the type the trail names a link by.
     */
    private static function link(): Model&AuditedRecord
    {
        return new #[Table('sign_in_links')] class extends Model implements AuditedRecord
        {
            use Audited;
            use HasPublicId;

            /**
             * Each column's audit class, as the link declared them.
             *
             * @return array<string, AuditClass>
             */
            #[Override]
            public static function auditClasses(): array
            {
                return [
                    'public_id' => AuditClass::Ordinary,
                    'person_id' => AuditClass::Ordinary,
                    'type' => AuditClass::Ordinary,
                    'fingerprint' => AuditClass::Secret,
                    'expires_at' => AuditClass::Ordinary,
                    'used_at' => AuditClass::Ordinary,
                    'reauthentication_id' => AuditClass::Ordinary,
                    'sign_in_address_check_id' => AuditClass::Ordinary,
                    'sign_in_session_id' => AuditClass::Ordinary,
                    'new_address' => AuditClass::Sensitive,
                    'security_change' => AuditClass::Ordinary,
                    'sign_in_address_change_id' => AuditClass::Ordinary,
                    'used_by_browser' => AuditClass::Secret,
                    'started_sign_in_session_id' => AuditClass::Ordinary,
                    'went_to' => AuditClass::Ordinary,
                    'created_at' => AuditClass::Ordinary,
                    'updated_at' => AuditClass::Ordinary,
                ];
            }

            /**
             * What each reference column refers to, as the link declared it.
             *
             * @return array<string, AuditReference>
             */
            #[Override]
            public static function auditReferences(): array
            {
                return [
                    'person_id' => AuditReference::toRecord(Person::class),
                    'reauthentication_id' => AuditReference::toRecord(Reauthentication::class),
                    'sign_in_address_check_id' => AuditReference::toRecord(SignInAddressCheck::class),
                    'sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
                    'sign_in_address_change_id' => AuditReference::toRecord(SignInAddressChange::class),
                    'started_sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
                ];
            }

            /**
             * The type the trail names a link by.
             */
            #[Override]
            public function getAuditRecordType(): string
            {
                return 'signInLink';
            }
        };
    }
};
