<?php

/*
 * A membership can no longer be paused (docs/design.md MEM-6, D241). What was stored for it goes: whether
 * a plan allowed a pause, and every pause on file.
 *
 * Each pause is deleted through the records' audit path, as the system's doing, so the trail says it
 * went; then its table is dropped. A pause never moved a paid period, so a membership that was paused
 * now stands on its paid periods alone: good while one covers the day, then in grace for the plan's
 * grace period after its last paid day, counted in calendar days, then lapsed. The plan's column is
 * dropped with nothing to move. The two hooks of a pause and its end are no longer announced: each
 * webhook subscription that chose them is changed through its audit path to choose the rest, and one
 * that chose nothing else is removed, as an admin's removal does. The working rows that named them, the
 * claims that a change was announced and the announcements and deliveries waiting or kept, go with them.
 * A fresh install has none of these, and changes nothing but the schema.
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
use App\Models\Hooks\WebhookSubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditReference;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noMembershipPause';

    /** The names of the two hooks that are no longer announced. */
    private const array HOOKS = ['membership.paused', 'membership.resumed'];

    /**
     * Delete every pause and drop its table, drop the plan's column, and take the two hooks out of what
     * is stored.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach (self::pause()->newQuery()->orderBy('id')->get() as $pause) {
                $pause->delete();
            }
            $this->unsubscribe();
        });
        Schema::drop('membership_pauses');
        Schema::table('plans', static function (Blueprint $table): void {
            $table->dropColumn('allows_pause');
        });

        $store = app(WorkingStore::class);
        $store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $table): int => $table->whereIn('hook', self::HOOKS)->delete());
        $store->write(WorkingTable::HookDeliveries, static fn (Builder $table): int => $table->whereIn('hook_name', self::HOOKS)->delete());
        $store->write(WorkingTable::HookOutbox, static fn (Builder $table): int => $table->whereIn('name', self::HOOKS)->delete());
    }

    /**
     * Take the two hooks out of every subscription that chose them, and remove one left with none.
     */
    private function unsubscribe(): void
    {
        $subscriptions = app(WebhookSubscriptions::class);
        foreach ((new WebhookSubscription)->newQuery()->orderBy('id')->get() as $subscription) {
            $kept = array_values(array_diff($subscription->hooks, self::HOOKS));
            if ($kept === $subscription->hooks) {
                continue;
            }
            if ($kept === [] && $subscription->removed_at === null) {
                $subscriptions->remove($subscription);

                continue;
            }
            $subscription->hooks = $kept;
            $subscription->save();
        }
    }

    /**
     * A pause as it was stored, made a record here so that its deletion is written through the audit
     * path under the kind the trail already names it by.
     */
    private static function pause(): Model&AuditedRecord
    {
        return new #[Table('membership_pauses')] class extends Model implements AuditedRecord
        {
            use Audited;
            use HasPublicId;

            /**
             * Each column's audit class, as the pause declared them.
             *
             * @return array<string, AuditClass>
             */
            #[Override]
            public static function auditClasses(): array
            {
                return [
                    'public_id' => AuditClass::Ordinary,
                    'membership_id' => AuditClass::Ordinary,
                    'starts_on' => AuditClass::Ordinary,
                    'resumes_on' => AuditClass::Ordinary,
                    'reason' => AuditClass::Sensitive,
                    'paused_by_person_id' => AuditClass::Ordinary,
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
                    'membership_id' => AuditReference::toRecord(Membership::class),
                    'paused_by_person_id' => AuditReference::toRecord(Person::class),
                ];
            }

            /**
             * The kind the trail names a pause by.
             */
            #[Override]
            public function getAuditRecordType(): string
            {
                return 'membershipPause';
            }
        };
    }
};
