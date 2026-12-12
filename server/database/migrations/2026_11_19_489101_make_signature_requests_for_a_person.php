<?php

/*
 * A signature request made for a person (docs/design.md AGR-6, MEM-22): a request is no longer only a
 * check-in's. `signature_requests.event_check_in_id` may be null, for a request made for a person at
 * onboarding, and every request gains `person_id`, the person it asks to sign, and `agreement_id`, the
 * agreement it asks them to sign. Both are required, with no foreign key that acts (R51), and are indexed
 * with how the request reaches the person, which the count of links for a person and agreement reads.
 *
 * The requests there are each a check-in's. Each is given the person of its check-in's registration, and
 * the agreement of the signature that names it, or, where none does, the waiver its class asks now. A
 * request with neither has ended: no signature names it and its class asks no waiver that is set up. It is
 * deleted, as the system's doing, through the records' audit path, so the trail says it went. A fresh
 * install has none, and changes nothing but the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\AuditedRecord;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditClass;
use App\Enums\CredentialType;
use App\Models\Agreements\Agreement;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Services\Events\EventRepository;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditReference;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:signatureRequestsForAPerson';

    /**
     * Add the columns, fill them for the requests there, delete those with no agreement, and require both.
     */
    public function up(): void
    {
        Schema::table('signature_requests', function (Blueprint $table): void {
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('agreement_id')->nullable()->constrained('agreements');
            $table->index(['person_id', 'agreement_id', 'delivery']);
        });
        DB::statement('ALTER TABLE signature_requests ALTER COLUMN event_check_in_id DROP NOT NULL');

        DB::update(<<<'SQL'
            UPDATE signature_requests SET person_id = event_registrations.person_id
            FROM event_check_ins JOIN event_registrations ON event_registrations.id = event_check_ins.event_registration_id
            WHERE event_check_ins.id = signature_requests.event_check_in_id AND signature_requests.person_id IS NULL
            SQL);
        DB::update(<<<'SQL'
            UPDATE signature_requests SET agreement_id = signed.agreement_id
            FROM (
                SELECT DISTINCT ON (agreement_signatures.signature_request_id) agreement_signatures.signature_request_id, agreement_versions.agreement_id
                FROM agreement_signatures JOIN agreement_versions ON agreement_versions.id = agreement_signatures.agreement_version_id
                WHERE agreement_signatures.signature_request_id IS NOT NULL
                ORDER BY agreement_signatures.signature_request_id, agreement_signatures.id
            ) AS signed
            WHERE signed.signature_request_id = signature_requests.id AND signature_requests.agreement_id IS NULL
            SQL);

        // The waiver is read as it was kept then: the agreement whose key the setting names, where it asks one.
        $events = app(EventRepository::class);
        $named = DB::table('settings')->where('name', 'eventWaiverAgreement')->value('value');
        $waiverKey = is_string($named) ? json_decode($named, true) : null;
        $waiverId = is_string($waiverKey) && $waiverKey !== '' ? DB::table('agreements')->where('key', $waiverKey)->value('id') : null;
        $waivers = [];
        $unsigned = DB::table('signature_requests')
            ->join('event_check_ins', 'event_check_ins.id', '=', 'signature_requests.event_check_in_id')
            ->join('event_registrations', 'event_registrations.id', '=', 'event_check_ins.event_registration_id')
            ->whereNull('signature_requests.agreement_id')
            ->orderBy('signature_requests.id')
            ->get(['signature_requests.id', 'event_registrations.event_id']);
        foreach ($unsigned as $row) {
            $eventKey = (int) $row->event_id;
            if (! array_key_exists($eventKey, $waivers)) {
                $event = (new Event)->newQuery()->whereKey($eventKey)->first();
                $waivers[$eventKey] = $event !== null && $waiverId !== null && $events->rulesOf($event)->agreementsAsked ? (int) $waiverId : null;
            }
            if ($waivers[$eventKey] !== null) {
                DB::table('signature_requests')->where('id', $row->id)->update(['agreement_id' => $waivers[$eventKey]]);
            }
        }

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): bool {
            foreach (self::request()->newQuery()->where(static fn (Builder $query): Builder => $query->whereNull('agreement_id')->orWhereNull('person_id'))->orderBy('id')->get() as $request) {
                $request->delete();
            }

            return true;
        });

        DB::statement('ALTER TABLE signature_requests ALTER COLUMN person_id SET NOT NULL');
        DB::statement('ALTER TABLE signature_requests ALTER COLUMN agreement_id SET NOT NULL');
    }

    /**
     * A request as it is stored, made a record here so that its deletion is written through the audit path
     * under the type the trail already names it by.
     */
    private static function request(): Model&AuditedRecord
    {
        return new #[Table('signature_requests')] class extends Model implements AuditedRecord
        {
            use Audited;
            use HasPublicId;

            /**
             * Each column's audit class, as the request declares them.
             *
             * @return array<string, AuditClass>
             */
            #[Override]
            public static function auditClasses(): array
            {
                return [
                    'public_id' => AuditClass::Ordinary,
                    'event_check_in_id' => AuditClass::Ordinary,
                    'person_id' => AuditClass::Ordinary,
                    'agreement_id' => AuditClass::Ordinary,
                    'delivery' => AuditClass::Ordinary,
                    'made_by_person_id' => AuditClass::Ordinary,
                    'secret_fingerprint' => AuditClass::Secret,
                    'sent_to_address' => AuditClass::Sensitive,
                    'address_typed' => AuditClass::Ordinary,
                    'sent_to_person_id' => AuditClass::Ordinary,
                    'expires_at' => AuditClass::Ordinary,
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
                    'event_check_in_id' => AuditReference::toRecord(EventCheckIn::class),
                    'person_id' => AuditReference::toRecord(Person::class),
                    'agreement_id' => AuditReference::toRecord(Agreement::class),
                    'made_by_person_id' => AuditReference::toRecord(Person::class),
                    'sent_to_person_id' => AuditReference::toRecord(Person::class),
                ];
            }

            /**
             * The type the trail names a request by.
             */
            #[Override]
            public function getAuditRecordType(): string
            {
                return 'signatureRequest';
            }
        };
    }
};
