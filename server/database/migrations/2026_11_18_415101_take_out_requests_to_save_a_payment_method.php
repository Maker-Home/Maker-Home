<?php

/*
 * Nobody is sent a request to save a payment method (docs/design.md PAY-9): a member saves, replaces and
 * removes their own, signed in, in the portal, and no link saves one where nothing is owed. What was stored
 * for the requests goes.
 *
 * It first makes sure that nothing it has no rule for names a request: a foreign key to the table of
 * requests, or a queue's item of a request on a queue other than Payments to recover. Where one is found, it
 * stops with a message saying what it found, and changes nothing.
 *
 * Otherwise, as the system's doing, each of these is deleted through the records' audit path, so the trail
 * says it went: each request, each link of the type that saved a method for one with each exchange of it,
 * each take and note left on a request's item of the queue Payments to recover, the stored value of the
 * link's lifetime setting, and the wordings, preferences and shared places of the two notices, the one that
 * asked and the one that said a method was saved. The tokens of the sessions those links were exchanged for
 * are revoked. From the working tables go the steps of a request's sequence not yet sent, the answers kept
 * for a repeat of the three writes of requests, and the jobs of a reminder and of the notice of a saved
 * method still waiting. Then the table of requests is dropped, with no cascade.
 *
 * It leaves the trail, every message already sent, each sign-in session as it is, and every method saved
 * through a link with its checkout, which are the person's own. A fresh install has none of these, and
 * changes nothing but the schema.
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
use App\Models\Settings\Setting;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Models\Tasks\TaskAssignment;
use App\Models\Tasks\TaskNote;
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
    private const string CAUSE = 'migration:noMethodRequest';

    /** The table of requests. */
    private const string TABLE = 'method_requests';

    /** The type of link that saved a method for a request. */
    private const string LINK_TYPE = 'saveMethod';

    /** The stored setting of that link's lifetime. */
    private const string SETTING = 'saveMethodLinkSeconds';

    /** The queue a request's item was on, and the type of record its items named. */
    private const string QUEUE = 'paymentsToRecover';

    /** The type of record a request's queue item named. */
    private const string RECORD_TYPE = 'methodRequest';

    /** The notice that asked, and the notice that a method was saved. */
    private const array NOTICES = ['recovery.methodRequested', 'recovery.methodSaved'];

    /** The sequence of a request. */
    private const string SEQUENCE = 'recovery.methodRequest';

    /** The three writes of requests, whose answers were kept for a repeat. */
    private const array OPERATIONS = ['startMethodRequests', 'startMethodRequestCheckout', 'sendMethodRequestReminder'];

    /** The jobs of a reminder and of the notice of a saved method. */
    private const array JOBS = ['App\\Jobs\\Recovery\\SendMethodRequestReminder', 'App\\Jobs\\Recovery\\SendMethodSavedNotice'];

    /**
     * Stop where something with no rule names a request; otherwise delete what was stored for requests and
     * drop their table.
     *
     * @throws RuntimeException When something with no rule names a request.
     */
    public function up(): void
    {
        $unruled = $this->unruled();
        if ($unruled !== []) {
            throw new RuntimeException('Requests to save a payment method are named where this upgrade has no rule for them: '.implode('; ', $unruled).'. Nothing was changed. Take each out before this upgrade is run again.');
        }

        /** @var list<int> $sessions The sessions the links were exchanged for. */
        $sessions = [];
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use (&$sessions): void {
            foreach ((new SinglePurposeLink)->newQuery()->where('type', self::LINK_TYPE)->orderBy('id')->get() as $link) {
                foreach ((new LinkExchange)->newQuery()->where('single_purpose_link_id', $link->id)->orderBy('id')->get() as $exchange) {
                    $sessions[] = $exchange->sign_in_session_id;
                    $exchange->delete();
                }
                $link->delete();
            }
            $kept = [
                [new TaskAssignment, ['queue_key' => self::QUEUE, 'record_type' => self::RECORD_TYPE]],
                [new TaskNote, ['queue_key' => self::QUEUE, 'record_type' => self::RECORD_TYPE]],
                [new Setting, ['name' => self::SETTING]],
            ];
            foreach ($kept as [$model, $where]) {
                foreach ($model->newQuery()->where($where)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
            }
            foreach ([new NotificationWording, new NotificationPreference, (new NotificationDestination)->setTable(Schema::hasTable('notification_shared_places') ? 'notification_shared_places' : 'notification_destinations')] as $model) {
                foreach ($model->newQuery()->whereIn('notification_key', self::NOTICES)->orderBy('id')->get() as $record) {
                    $record->delete();
                }
            }
            foreach (self::request()->newQuery()->orderBy('id')->get() as $request) {
                $request->delete();
            }
        });

        $store = app(WorkingStore::class);
        $tokenOwners = (new SignInSession)->newQuery()->whereIn('id', $sessions)->pluck('public_id')->all();
        $store->write(WorkingTable::OauthRefreshTokens, static fn (Builder $renewals): int => $renewals->where('revoked', false)
            ->whereIn('access_token_id', DB::table('oauth_access_tokens')->select('id')->whereIn('user_id', $tokenOwners))->update(['revoked' => true]));
        $store->write(WorkingTable::OauthAccessTokens, static fn (Builder $tokens): int => $tokens->whereIn('user_id', $tokenOwners)->where('revoked', false)->update(['revoked' => true]));
        $store->write(WorkingTable::NotificationStepSends, static fn (Builder $steps): int => $steps->where('sequence_key', self::SEQUENCE)->whereNull('sent_at')->delete());
        $store->write(WorkingTable::IdempotencyKeys, static fn (Builder $answers): int => $answers->whereIn('operation_id', self::OPERATIONS)->delete());
        // A payload's text is searched and never read as JSON: it may hold an escaped NUL, which PostgreSQL's
        // JSON types refuse.
        $store->write(WorkingTable::Jobs, static fn (Builder $jobs): int => $jobs->where(static function (Builder $named): void {
            foreach (self::JOBS as $job) {
                $named->orWhereRaw('position(? IN payload) > 0', ['"displayName":'.json_encode($job, JSON_THROW_ON_ERROR)]);
            }
        })->delete());

        Schema::drop(self::TABLE);
    }

    /**
     * What names a request that this upgrade has no rule for, in a few words each.
     *
     * @return list<string>
     */
    private function unruled(): array
    {
        $found = [];
        foreach (DB::select('SELECT conrelid::regclass::text AS holder FROM pg_constraint WHERE contype = ? AND confrelid = ?::regclass ORDER BY 1', ['f', self::TABLE]) as $key) {
            $found[] = 'a foreign key of the table '.$key->holder;
        }
        foreach (['queue_item_takes' => 'take', 'queue_item_notes' => 'note'] as $table => $what) {
            $count = DB::table($table)->where('record_type', self::RECORD_TYPE)->where('queue_key', '!=', self::QUEUE)->count();
            if ($count > 0) {
                $found[] = "{$count} queue item {$what}(s) on a queue other than Payments to recover";
            }
        }

        return $found;
    }

    /**
     * A request as it was stored, made a record here so that its deletion is written through the audit path
     * under the type the trail already names it by.
     */
    private static function request(): Model&AuditedRecord
    {
        return new #[Table('method_requests')] class extends Model implements AuditedRecord
        {
            use Audited;
            use HasPublicId;

            /**
             * Each column's audit class, as the request declared them.
             *
             * @return array<string, AuditClass>
             */
            #[Override]
            public static function auditClasses(): array
            {
                return [
                    'public_id' => AuditClass::Ordinary,
                    'person_id' => AuditClass::Ordinary,
                    'reason' => AuditClass::Ordinary,
                    'requested_by_person_id' => AuditClass::Ordinary,
                    'requested_at' => AuditClass::Ordinary,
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
                    'requested_by_person_id' => AuditReference::toRecord(Person::class),
                ];
            }

            /**
             * The type the trail names a request by.
             */
            #[Override]
            public function getAuditRecordType(): string
            {
                return 'methodRequest';
            }
        };
    }
};
